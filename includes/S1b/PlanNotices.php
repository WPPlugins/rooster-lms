<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Notify\NotificationKey;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\UnitAuthority;
use RoosterLMS\Plans\AssignmentStatus;

defined( 'ABSPATH' ) || exit;

final class PlanNotices {

	public static function on_expiring( $assignment_id, $days = 0, $org_id = 0, $user_id = 0 ): void {
		$payload = array(
			'assignment_id' => (int) $assignment_id,
			'days'          => (int) $days,
		);
		self::queue( NotificationKey::PLAN_EXPIRING, (int) $org_id, (int) $user_id, $payload );
	}

	public static function on_status( $assignment_id, $status = '', $org_id = 0, $user_id = 0 ): void {
		$status = AssignmentStatus::from_slug( is_string( $status ) ? $status : '' );
		if ( AssignmentStatus::GRACE !== $status && AssignmentStatus::LAPSED !== $status ) {
			return;
		}
		$payload = array(
			'assignment_id' => (int) $assignment_id,
			'plan_status'   => $status->value,
		);
		self::queue( NotificationKey::PLAN_STATUS, (int) $org_id, (int) $user_id, $payload );
	}

	public static function recipients( int $org_id, int $user_id ): array {
		if ( $org_id <= 0 ) {
			return $user_id > 0 ? array( $user_id ) : array();
		}
		return UnitAuthority::users( UnitAuthority::holders( $org_id, array( 0 ), MemberRole::MANAGER->value, UnitAuthority::ORG_WIDE | UnitAuthority::STAFF ) );
	}

	public static function deliverable( NotificationKey $key, array $payload ): bool {
		$a = Services::plan_repo()->assignment( (int) ( $payload['assignment_id'] ?? 0 ) );
		if ( null === $a ) {
			return false;
		}
		if ( NotificationKey::PLAN_STATUS === $key ) {
			return (int) ( $payload['plan_status'] ?? 0 ) === $a->status->value;
		}
		$days = (int) ( $payload['days'] ?? 0 );
		if ( AssignmentStatus::ACTIVE !== $a->status || null === $a->ends_at || $days <= 0 ) {
			return false;
		}
		$left = (int) strtotime( $a->ends_at . ' UTC' ) - \RoosterLMS\Core\Clock::timestamp();
		return $left > 0 && $left <= ( $days + 1 ) * DAY_IN_SECONDS;
	}

	public static function message( NotificationKey $key, int $user_id, int $org_id, string $lang, array $payload ): array {
		$a     = Services::plan_repo()->assignment( (int) ( $payload['assignment_id'] ?? 0 ) );
		$title = null === $a ? '' : ( OrgPlan::titles( array( $a->plan_id ), $lang )[ $a->plan_id ] ?? '' );
		$org   = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		$who   = null === $org ? '' : \RoosterLMS\Orgs\OrgBranding::of( $org, $lang, $user_id )->name;
		$lines = array();
		if ( NotificationKey::PLAN_EXPIRING === $key ) {
			$days    = max( 1, (int) ( $payload['days'] ?? 0 ) );
			$subject = sprintf(
				/* translators: 1: plan name, 2: number of days. */
				_n( 'Your plan “%1$s” ends in %2$s day', 'Your plan “%1$s” ends in %2$s days', $days, 'rooster-lms' ),
				$title,
				number_format_i18n( $days )
			);
			$intro = '' !== $who
				/* translators: %s: organisation name. */
				? sprintf( __( 'The plan of %s is ending soon. Renew it to keep your people\'s courses without a break.', 'rooster-lms' ), $who )
				: __( 'Your plan is ending soon. Renew it to keep your courses without a break.', 'rooster-lms' );
			if ( null !== $a && null !== $a->ends_at ) {
				/* translators: %s: date. */
				$lines[] = sprintf( __( 'Ends on %s', 'rooster-lms' ), Format::date( $a->ends_at ) );
			}
		} elseif ( AssignmentStatus::LAPSED->value === (int) ( $payload['plan_status'] ?? 0 ) ) {
			/* translators: %s: plan name. */
			$subject = sprintf( __( 'Your plan “%s” has lapsed', 'rooster-lms' ), $title );
			$intro   = __( 'The courses of the plan are suspended. Progress and certificates are kept, and renewing the plan restores the courses.', 'rooster-lms' );
		} else {
			/* translators: %s: plan name. */
			$subject = sprintf( __( 'Your plan “%s” has ended', 'rooster-lms' ), $title );
			$intro   = __( 'The plan has ended. Access continues for a short grace period; renew the plan to keep it.', 'rooster-lms' );
			if ( null !== $a && null !== $a->grace_ends_at ) {
				/* translators: %s: date. */
				$lines[] = sprintf( __( 'Courses stay open until %s', 'rooster-lms' ), Format::date( $a->grace_ends_at ) );
			}
		}
		$url = '';
		if ( AccountUrls::has_page() ) {
			$url = $org_id > 0 ? AccountUrls::url( 'organisation', 'staff' ) : AccountUrls::url( 'courses', 'learner' );
		}
		return array(
			'subject' => $subject,
			'intro'   => $intro,
			'list'    => array(
				array(
					'course_id' => 0,
					'title'     => $title,
					'url'       => $url,
					'items'     => array_map(
						static fn( string $line ): array => array(
							'title' => $line,
							'url'   => '',
						),
						$lines
					),
				),
			),
		);
	}

	private static function queue( NotificationKey $key, int $org_id, int $user_id, array $payload ): void {
		if ( $payload['assignment_id'] <= 0 ) {
			return;
		}
		foreach ( self::recipients( $org_id, $user_id ) as $recipient ) {
			Services::notifier()->queue( $key, $recipient, $org_id, $payload, Actor::job() );
		}
	}
}
