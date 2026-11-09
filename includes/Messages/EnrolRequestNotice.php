<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Account\AccountMode;
use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Admin\CourseLearners\CourseLearnersPage;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolRequests;
use RoosterLMS\Enrolment\RequestStatus;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class EnrolRequestNotice {

	public const MAX = 200;

	public static function register(): void {
		add_action( 'rooster_lms_enrol_request_created', array( self::class, 'created' ), 20, 1 );
		add_action( 'rooster_lms_enrol_request_decided', array( self::class, 'decided' ), 20, 1 );
	}

	public static function created( $id ): int {
		$row = EnrolRequests::get( (int) $id );
		if ( null === $row ) {
			return 0;
		}
		$people = self::recipients( $row );
		foreach ( $people as $person ) {
			Services::notifier()->queue(
				NotificationKey::ENROL_REQUEST_NEW,
				$person,
				0,
				array(
					'request_ids' => array( (int) $id ),
					'course_ids'  => array( (int) $row['course_id'] ),
				),
				Actor::system()
			);
		}
		return count( $people );
	}

	public static function decided( $id ): int {
		$row = EnrolRequests::get( (int) $id );
		if ( null === $row || (int) $row['user_id'] <= 0 ) {
			return 0;
		}
		Services::notifier()->queue(
			NotificationKey::ENROL_REQUEST_DECIDED,
			(int) $row['user_id'],
			0,
			array(
				'request_ids' => array( (int) $id ),
				'course_ids'  => array( (int) $row['course_id'] ),
			),
			Actor::system()
		);
		return 1;
	}

	public static function recipients( array $row ): array {
		$key = NotificationKey::ENROL_REQUEST_NEW;
		$t   = TemplateRepository::default_row( $key->value, Side::STAFF );
		if ( null === $t && null !== Catalog::entry( $key->value ) && Seeder::seed() > 0 ) {
			$t = TemplateRepository::default_row( $key->value, Side::STAFF );
		}
		if ( null === $t || ! $t->enabled ) {
			return array();
		}
		$learner = (int) $row['user_id'];
		$out     = array();
		foreach ( Recipients::staff( $t->staff_roles, (int) $row['course_id'], 0, (int) $row['org_id'], $learner ) as $id ) {
			if ( $id > 0 && $id !== $learner && EnrolRequests::can_decide( $id, $row ) ) {
				$out[] = $id;
			}
		}
		sort( $out );
		return $out;
	}

	public static function merge( array $old, array $change ): array {
		foreach ( array( 'request_ids', 'course_ids' ) as $field ) {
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
		return array() === $keep ? null : array_merge( $payload, array( 'request_ids' => $keep ) );
	}

	private static function rows( NotificationKey $key, int $recipient, array $payload ): array {
		$out = array();
		foreach ( EnrolRequests::get_many( array_slice( (array) ( $payload['request_ids'] ?? array() ), 0, self::MAX ) ) as $id => $row ) {
			$status = (int) $row['status'];
			$ok     = NotificationKey::ENROL_REQUEST_NEW === $key
				? RequestStatus::PENDING->value === $status && EnrolRequests::can_decide( $recipient, $row )
				: in_array( $status, array( RequestStatus::APPROVED->value, RequestStatus::REJECTED->value, RequestStatus::CLOSED->value ), true ) && (int) $row['user_id'] === $recipient;
			if ( $ok ) {
				$out[ (int) $id ] = $row;
			}
		}
		return $out;
	}

	public static function requests_url( int $user_id, int $course_id ): string {
		if ( '' !== AccountUrls::page_url() ) {
			return AccountUrls::url( 'students', AccountMode::STAFF->value, array( 'rl_view' => 'requests' ) );
		}
		unset( $user_id );
		return CourseLearnersPage::url( $course_id, array( CourseLearnersPage::VIEW_ARG => CourseLearnersPage::REQUESTS_VIEW ) );
	}

	public static function message( NotificationKey $key, \WP_User $user, string $lang, array $payload ): ?array {
		$staff = NotificationKey::ENROL_REQUEST_NEW === $key;
		$t     = TemplateRepository::default_row( $key->value, $staff ? Side::STAFF : Side::LEARNER );
		$rows  = self::rows( $key, (int) $user->ID, $payload );
		if ( null === $t || array() === $rows ) {
			return null;
		}
		return Switcher::with(
			$lang,
			static function () use ( $t, $user, $lang, $rows, $staff ): array {
				$courses  = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) );
				$titles   = Services::posts()->titles( ObjectType::COURSE, $courses, $lang );
				$learners = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ) );
				$names    = array();
				if ( $staff ) {
					cache_users( $learners );
					foreach ( $learners as $id ) {
						$u            = get_userdata( $id );
						$names[ $id ] = $u instanceof \WP_User ? (string) $u->display_name : '';
					}
				}
				$font = 'font-family:Arial,Helvetica,sans-serif;';
				$link = 'color:#2a69b8;text-decoration:none;';
				$html = '<ul style="' . $font . 'margin:0 0 18px;padding-inline-start:22px;font-size:14px;line-height:1.5;">';
				foreach ( $rows as $row ) {
					$course = (int) $row['course_id'];
					$title  = trim( wp_strip_all_tags( (string) ( $titles[ $course ]['title'] ?? '' ) ) );
					if ( $staff ) {
						$html .= '<li><strong>' . esc_html( $title ) . '</strong> &middot; ' . esc_html( $names[ (int) $row['user_id'] ] ?? '' );
						if ( '' !== (string) $row['note'] ) {
							$html .= '<br />' . esc_html( wp_html_excerpt( (string) $row['note'], 300, '…' ) );
						}
						$html .= ' &middot; <a href="' . esc_url( self::requests_url( (int) $user->ID, $course ) ) . '" style="' . $link . '">' . esc_html__( 'Open the requests', 'rooster-lms' ) . '</a></li>';
						continue;
					}
					$approved = RequestStatus::APPROVED->value === (int) $row['status'];
					$closed   = RequestStatus::CLOSED->value === (int) $row['status'];
					$url   = $closed ? '' : Urls::course_url( $course, $lang );
					$text  = $approved ? __( 'Your request was approved: welcome to the course. You can start now.', 'rooster-lms' ) : __( 'We are sorry: your request could not be accepted this time.', 'rooster-lms' );
					$text  = $closed ? __( 'We are sorry: this course has been archived and takes no new learners, so your request could not be approved. If it opens again, you are welcome to ask again.', 'rooster-lms' ) : $text;
					$html .= '<li><strong>' . esc_html( $title ) . '</strong><br />' . esc_html( $text );
					if ( '' !== (string) $row['decision_note'] ) {
						$html .= '<br /><strong>' . esc_html__( 'Note from staff:', 'rooster-lms' ) . '</strong> ' . nl2br( esc_html( (string) $row['decision_note'] ) );
					}
					if ( '' !== $url ) {
						$html .= '<br /><a href="' . esc_url( $url ) . '" style="' . $link . '">' . esc_html( $approved ? __( 'Start the course', 'rooster-lms' ) : __( 'See the course', 'rooster-lms' ) ) . '</a>';
					}
					$html .= '</li>';
				}
				$html .= '</ul>';
				$first = reset( $rows );
				$ctx   = new Context( (int) $user->ID, $lang, $staff && 1 === count( $learners ) ? $learners[0] : (int) $user->ID, (int) $first['course_id'], 0, 0, 0, 0, 0, 0, array( 'message.details' => $html ) );
				$out   = Renderer::render( $t, $ctx );
				return array(
					'subject' => $out['subject'],
					'html'    => $out['html'],
				);
			}
		);
	}
}
