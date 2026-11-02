<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\Reports\ReportReason;
use RoosterLMS\Assessment\Reports\ReportStatus;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class QuizReportNotice {

	public const MAX = 200;

	public static function register(): void {
		add_action( 'rooster_lms_quiz_report_created', array( self::class, 'created' ), 20, 1 );
		add_action( 'rooster_lms_quiz_report_answered', array( self::class, 'answered' ), 20, 1 );
	}

	public static function created( $id ): int {
		$row     = Services::quiz_reports()->get( (int) $id );
		$attempt = null === $row ? null : Services::attempt_repo()->get( (int) $row['attempt_id'] );
		if ( null === $attempt ) {
			return 0;
		}
		$people = self::recipients( $attempt );
		foreach ( $people as $person ) {
			Services::notifier()->queue(
				NotificationKey::QUIZ_REPORT_NEW,
				$person,
				0,
				array(
					'report_ids' => array( (int) $id ),
					'course_ids' => array( $attempt->course_id ),
				),
				Actor::system()
			);
		}
		return count( $people );
	}

	public static function answered( $id ): int {
		$row = Services::quiz_reports()->get( (int) $id );
		if ( null === $row || (int) $row['user_id'] <= 0 ) {
			return 0;
		}
		$attempt = Services::attempt_repo()->get( (int) $row['attempt_id'] );
		Services::notifier()->queue(
			NotificationKey::QUIZ_REPORT_ANSWERED,
			(int) $row['user_id'],
			0,
			array(
				'report_ids' => array( (int) $id ),
				'course_ids' => null === $attempt ? array() : array( $attempt->course_id ),
			),
			Actor::system()
		);
		return 1;
	}

	public static function recipients( Attempt $a ): array {
		$key = NotificationKey::QUIZ_REPORT_NEW;
		$row = TemplateRepository::default_row( $key->value, Side::STAFF );
		if ( null === $row && null !== Catalog::entry( $key->value ) && Seeder::seed() > 0 ) {
			$row = TemplateRepository::default_row( $key->value, Side::STAFF );
		}
		if ( null === $row || ! $row->enabled ) {
			return array();
		}
		$people = array();
		if ( $row->staff_roles & StaffRoles::TRAINERS ) {
			$people = array_map( 'intval', array_keys( Services::course_staff()->for_course( $a->course_id ) ) );
		}
		if ( $row->staff_roles & StaffRoles::ADMINS ) {
			$people = array_merge( $people, Recipients::admins() );
		}
		$out = array();
		foreach ( array_unique( $people ) as $id ) {
			if ( $id > 0 && $id !== $a->user_id && Services::quiz_reports()->can_view( $id, $a ) ) {
				$out[] = $id;
			}
		}
		sort( $out );
		return $out;
	}

	public static function merge( array $old, array $change ): array {
		foreach ( array( 'report_ids', 'course_ids' ) as $field ) {
			$ids = CourseRepository::ids( array_merge( (array) ( $old[ $field ] ?? array() ), (array) ( $change[ $field ] ?? array() ) ) );
			sort( $ids );
			if ( array() !== $ids ) {
				$old[ $field ] = array_slice( $ids, 0, self::MAX );
			}
		}
		return $old;
	}

	public static function deliverable( NotificationKey $key, int $recipient, array $payload ): ?array {
		$keep = array_keys( self::rows( $key, $recipient, $payload ) );
		return array() === $keep ? null : array_merge( $payload, array( 'report_ids' => $keep ) );
	}

	private static function rows( NotificationKey $key, int $recipient, array $payload ): array {
		$rows = Services::quiz_reports()->get_many( array_slice( (array) ( $payload['report_ids'] ?? array() ), 0, self::MAX ) );
		$out  = array();
		foreach ( $rows as $id => $row ) {
			$attempt = Services::attempt_repo()->get( (int) $row['attempt_id'] );
			if ( null === $attempt ) {
				continue;
			}
			$ok = NotificationKey::QUIZ_REPORT_NEW === $key
				? ReportStatus::OPEN->value === (int) $row['status'] && Services::quiz_reports()->can_view( $recipient, $attempt )
				: ReportStatus::ANSWERED->value === (int) $row['status'] && (int) $row['user_id'] === $recipient;
			if ( $ok ) {
				$out[ (int) $id ] = array( $row, $attempt );
			}
		}
		return $out;
	}

	public static function message( NotificationKey $key, \WP_User $user, string $lang, array $payload ): ?array {
		$staff = NotificationKey::QUIZ_REPORT_NEW === $key;
		$t     = TemplateRepository::default_row( $key->value, $staff ? Side::STAFF : Side::LEARNER );
		$rows  = self::rows( $key, (int) $user->ID, $payload );
		if ( null === $t || array() === $rows ) {
			return null;
		}
		return Switcher::with(
			$lang,
			static function () use ( $t, $user, $lang, $rows, $staff ): array {
				$attempts = array_map( static fn( array $pair ): Attempt => $pair[1], $rows );
				$units    = Services::posts()->titles( ObjectType::UNIT, array_values( array_unique( array_map( static fn( Attempt $a ): int => $a->unit_id, $attempts ) ) ), $lang );
				$learners = array_values( array_unique( array_map( static fn( Attempt $a ): int => $a->user_id, $attempts ) ) );
				$names    = array();
				if ( $staff ) {
					cache_users( $learners );
					foreach ( $learners as $id ) {
						$u            = get_userdata( $id );
						$names[ $id ] = $u instanceof \WP_User ? (string) $u->display_name : '';
					}
				}
				$font = 'font-family:Arial,Helvetica,sans-serif;';
				$html = '<ul style="' . $font . 'margin:0 0 18px;padding-inline-start:22px;font-size:14px;line-height:1.5;">';
				foreach ( $rows as $id => $pair ) {
					list( $row, $a ) = $pair;
					$reason          = ( ReportReason::tryFrom( (int) $row['reason'] ) ?? ReportReason::OTHER )->label();
					$quiz            = (string) ( $units[ $a->unit_id ]['title'] ?? '' );
					$where           = 0 === (int) $row['question_id'] ? __( 'the whole attempt', 'rooster-lms' ) : __( 'one question', 'rooster-lms' );
					/* translators: 1: quiz title, 2: "the whole attempt" or "one question", 3: the reason picked. */
					$line = sprintf( __( '%1$s (%2$s): %3$s', 'rooster-lms' ), $quiz, $where, $reason );
					if ( $staff ) {
						$html .= '<li>' . esc_html( $line ) . ' &middot; ' . esc_html( $names[ $a->user_id ] ?? '' );
						if ( '' !== (string) $row['message'] ) {
							$html .= '<br />' . esc_html( wp_html_excerpt( (string) $row['message'], 300, '…' ) );
						}
						$html .= ' &middot; <a href="' . esc_url( AdminModule::page_url( \RoosterLMS\Admin\Reports\ReportsPage::SLUG, array( 'report' => (int) $id ) ) ) . '" style="color:#2a69b8;text-decoration:none;">' . esc_html__( 'Open the report', 'rooster-lms' ) . '</a></li>';
					} else {
						$url   = \RoosterLMS\Routing\Urls::item_url( $a->course_id, $a->item_id, $lang );
						$html .= '<li>' . esc_html( $line ) . '<br /><strong>' . esc_html__( 'Reply from staff:', 'rooster-lms' ) . '</strong> ' . nl2br( esc_html( (string) $row['reply'] ) )
							. ( '' !== $url ? ' &middot; <a href="' . esc_url( $url ) . '" style="color:#2a69b8;text-decoration:none;">' . esc_html__( 'Open the quiz', 'rooster-lms' ) . '</a>' : '' ) . '</li>';
					}
				}
				$html .= '</ul>';
				$first = reset( $rows );
				$a     = $first[1];
				$ctx   = new Context( (int) $user->ID, $lang, $staff && 1 === count( $learners ) ? $learners[0] : (int) $user->ID, $a->course_id, 0, 0, 0, 0, 0, 0, array( 'message.details' => $html ) );
				$out   = Renderer::render( $t, $ctx );
				return array(
					'subject' => $out['subject'],
					'html'    => $out['html'],
				);
			}
		);
	}
}
