<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\MA\AssignmentsTab;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\SubmissionStatus;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class GradingNotice {

	public const MAX = 200;

	public static function register(): void {
		add_action( 'rooster_lms_assignment_submitted', array( self::class, 'submitted' ), 20, 4 );
		add_action( 'rooster_lms_attempt_submitted', array( self::class, 'attempt' ), 20, 6 );
	}

	public static function submitted( $submission_id, $user_id, $item_id, $course_id ): int {
		unset( $item_id );
		$row = Services::assignments()->get_row( (int) $submission_id );
		if ( null === $row ) {
			return 0;
		}
		$graders = self::graders( (int) $course_id, (int) $user_id, static fn( int $grader ): bool => Services::assignments()->can_grade( $grader, $row ) );
		return self::queue(
			$graders,
			array(
				'course_ids'     => array( (int) $course_id ),
				'submission_ids' => array( (int) $submission_id ),
			)
		);
	}

	public static function attempt( $attempt_id, $user_id, $item_id, $course_id, $cycle, $status ): int {
		unset( $item_id, $cycle );
		if ( ! in_array( (string) $status, array( AttemptStatus::NEEDS_REVIEW->slug(), 'withheld' ), true ) ) {
			return 0;
		}
		$attempt = Services::attempt_repo()->get( (int) $attempt_id );
		if ( null === $attempt || AttemptStatus::NEEDS_REVIEW !== $attempt->status ) {
			return 0;
		}
		$graders = self::graders( (int) $course_id, (int) $user_id, static fn( int $grader ): bool => Services::grade_access()->can_grade( $grader, $attempt ) );
		return self::queue(
			$graders,
			array(
				'course_ids'  => array( (int) $course_id ),
				'attempt_ids' => array( (int) $attempt_id ),
			)
		);
	}

	public static function graders( int $course_id, int $learner_id, callable $can ): array {
		$key = NotificationKey::STAFF_TO_GRADE;
		$row = TemplateRepository::default_row( $key->value, Side::STAFF );
		if ( null === $row && null !== Catalog::entry( $key->value ) && Seeder::seed() > 0 ) {
			$row = TemplateRepository::default_row( $key->value, Side::STAFF );
		}
		if ( $course_id <= 0 || null === $row || ! $row->enabled ) {
			return array();
		}
		$people = array();
		if ( $row->staff_roles & StaffRoles::TRAINERS ) {
			$people = array_map( 'intval', array_keys( Services::course_staff()->for_course( $course_id ) ) );
		}
		if ( $row->staff_roles & StaffRoles::ADMINS ) {
			$people = array_merge( $people, Recipients::admins() );
		}
		$out = array();
		foreach ( array_unique( $people ) as $id ) {
			if ( $id > 0 && $id !== $learner_id && $can( $id ) ) {
				$out[] = $id;
			}
		}
		sort( $out );
		return $out;
	}

	private static function queue( array $graders, array $payload ): int {
		foreach ( $graders as $grader ) {
			Services::notifier()->queue( NotificationKey::STAFF_TO_GRADE, $grader, 0, $payload, Actor::system() );
		}
		return count( $graders );
	}

	public static function merge( array $old, array $change ): array {
		foreach ( array( 'course_ids', 'submission_ids', 'attempt_ids' ) as $field ) {
			$ids = CourseRepository::ids( array_merge( (array) ( $old[ $field ] ?? array() ), (array) ( $change[ $field ] ?? array() ) ) );
			sort( $ids );
			if ( array() !== $ids ) {
				$old[ $field ] = array_slice( $ids, 0, self::MAX );
			}
		}
		return $old;
	}

	public static function deliverable( int $recipient, array $payload ): ?array {
		$tries    = self::submissions( (array) ( $payload['submission_ids'] ?? array() ) );
		$tries    = array_filter( $tries, static fn( array $row ): bool => Services::assignments()->can_grade( $recipient, $row ) );
		$attempts = self::attempts( (array) ( $payload['attempt_ids'] ?? array() ) );
		$ok       = array() === $attempts ? array() : Services::grade_access()->gradable( $recipient, $attempts );
		$attempts = array_filter( $attempts, static fn( Attempt $a ): bool => ! empty( $ok[ $a->id ] ) );
		if ( array() === $tries && array() === $attempts ) {
			return null;
		}
		return array(
			'course_ids'     => CourseRepository::ids( array_merge( array_column( $tries, 'course_id' ), array_map( static fn( Attempt $a ): int => $a->course_id, $attempts ) ) ),
			'submission_ids' => array_values( array_map( 'intval', array_keys( $tries ) ) ),
			'attempt_ids'    => array_values( array_map( 'intval', array_keys( $attempts ) ) ),
		);
	}

	private static function submissions( array $ids ): array {
		$ids = array_slice( CourseRepository::ids( $ids ), 0, self::MAX );
		if ( array() === $ids ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND status = %d ORDER BY submitted_at, id /* outside-tx */',
				array_merge( array( Db::table( 'submissions' ) ), $ids, array( SubmissionStatus::SUBMITTED->value ) )

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = $row;
		}
		return $out;
	}

	private static function attempts( array $ids ): array {
		$ids = array_slice( CourseRepository::ids( $ids ), 0, self::MAX );
		if ( array() === $ids ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND status = %d ORDER BY submitted_at, id /* outside-tx */',
				array_merge( array( Db::table( 'attempts' ) ), $ids, array( AttemptStatus::NEEDS_REVIEW->value ) )

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['id'] ] = Attempt::from_row( $row );
		}
		return $out;
	}

	public static function message( Template $t, \WP_User $user, string $lang, array $payload ): ?array {
		$tries    = self::submissions( (array) ( $payload['submission_ids'] ?? array() ) );
		$attempts = self::attempts( (array) ( $payload['attempt_ids'] ?? array() ) );
		if ( array() === $tries && array() === $attempts ) {
			return null;
		}
		$lines = array();
		foreach ( $tries as $id => $row ) {
			$lines[] = array( (int) $row['course_id'], (int) $row['unit_id'], (int) $row['user_id'], 'assignment', AssignmentsTab::url( $id ) );
		}
		foreach ( $attempts as $id => $a ) {
			$lines[] = array( $a->course_id, $a->unit_id, $a->user_id, 'quiz', AdminModule::page_url( AdminModule::GRADING_SLUG, array( 'attempt' => $id ) ) );
		}
		return Switcher::with(
			$lang,
			static function () use ( $t, $user, $lang, $lines ): array {
				$courses = array_values( array_unique( array_column( $lines, 0 ) ) );
				$titles  = Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
				$units   = Services::posts()->titles( ObjectType::UNIT, array_values( array_unique( array_column( $lines, 1 ) ) ), $lang );
				$people  = array_values( array_unique( array_column( $lines, 2 ) ) );
				cache_users( $people );
				$names = array();
				foreach ( $people as $id ) {
					$u            = get_userdata( $id );
					$full         = $u instanceof \WP_User ? trim( (string) $u->first_name . ' ' . (string) $u->last_name ) : '';
					$names[ $id ] = '' !== $full ? $full : ( $u instanceof \WP_User ? (string) $u->display_name : '' );
				}
				$font = 'font-family:Arial,Helvetica,sans-serif;';
				$html = '';
				foreach ( $courses as $course ) {
					$html .= '<p style="' . $font . 'margin:0 0 6px;font-size:14px;font-weight:bold;color:#1d2327;">' . esc_html( (string) ( $titles[ $course ]['title'] ?? '' ) ) . '</p>';
					$html .= '<ul style="' . $font . 'margin:0 0 18px;padding-inline-start:22px;font-size:14px;line-height:1.5;">';
					foreach ( $lines as $line ) {
						if ( $line[0] !== $course ) {
							continue;
						}
						$kind  = 'assignment' === $line[3] ? _x( 'Assignment', 'homework', 'rooster-lms' ) : __( 'Quiz essays', 'rooster-lms' );
						$item  = (string) ( $units[ $line[1] ]['title'] ?? '' );
						$html .= '<li>' . esc_html( $kind . ': ' . $item ) . ' &middot; ' . esc_html( $names[ $line[2] ] ?? '' )
							. ' &middot; <a href="' . esc_url( $line[4] ) . '" style="color:#2a69b8;text-decoration:none;">' . esc_html__( 'Grade it', 'rooster-lms' ) . '</a></li>';
					}
					$html .= '</ul>';
				}
				$one = 1 === count( $people ) ? $people[0] : 0;
				$ctx = new Context( (int) $user->ID, $lang, $one, $courses[0] ?? 0, 0, 0, 0, 0, 0, 0, array( 'message.details' => $html ) );
				$out = Renderer::render( $t, $ctx );
				return array(
					'subject' => $out['subject'],
					'html'    => $out['html'],
				);
			}
		);
	}
}
