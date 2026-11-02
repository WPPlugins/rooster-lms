<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\ObjectState;
use RoosterLMS\Core\Clock;
use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Plans\AssignmentStatus;

defined( 'ABSPATH' ) || exit;

final class LaunchGrants {

	public const MARK_OPTION = 'rooster_lms_launch_grants_mark';

	public const LOOKBACK_DAYS = 7;

	public const BATCH = 20;

	private array $plan_courses = array();

	public static function run_due( int $limit = self::BATCH ): array {
		$self = new self();
		$out  = array(
			'courses' => 0,
			'granted' => 0,
			'more'    => false,
		);
		list( $launched, $out['more'] ) = $self->launched( max( 1, $limit ) );
		foreach ( $launched as $row ) {
			try {
				$done            = $self->course( (int) $row['id'] );
				$out['granted'] += $done['granted'];
			} catch ( DomainError | DbError $e ) {
				unset( $e );
			}
			++$out['courses'];
			update_option(
				self::MARK_OPTION,
				array(
					'at' => (string) $row['available_from'],
					'id' => (int) $row['id'],
				),
				false
			);
		}
		return $out;
	}

	public function launched( int $limit ): array {
		$now  = Clock::now();
		$mark = get_option( self::MARK_OPTION );
		$at   = is_array( $mark ) && is_string( $mark['at'] ?? null ) ? $mark['at'] : gmdate( 'Y-m-d H:i:s', Clock::timestamp() - self::LOOKBACK_DAYS * DAY_IN_SECONDS );
		$id   = is_array( $mark ) ? (int) ( $mark['id'] ?? 0 ) : 0;
		$rows = Db::rows(

				'SELECT id, available_from FROM %i WHERE state = %d AND ( coming_soon_flags & %d ) > 0 AND available_from IS NOT NULL AND available_from <= %s AND ( available_from > %s OR ( available_from = %s AND id > %d ) ) ORDER BY available_from, id LIMIT %d',
				Db::table( 'courses' ),
				ObjectState::ACTIVE->value,
				ComingSoonFlag::ON->value,
				$now,
				$at,
				$at,
				$id,
				$limit + 1

		);
		return array( array_slice( $rows, 0, $limit ), count( $rows ) > $limit );
	}

	public function course( int $course_id ): array {
		$out    = array(
			'plans'   => 0,
			'granted' => 0,
			'orgs'    => 0,
		);
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || ! $course->is_active() || $course->is_coming_soon( Clock::now() ) ) {
			return $out;
		}
		$now    = Clock::now();
		$grants = Services::grants();
		$open = Db::rows( 'SELECT plan_id, user_id, ends_at FROM %i WHERE org_id = 0 AND user_id > 0 AND status IN (%d, %d) AND starts_at <= %s AND ( ends_at IS NULL OR ends_at > %s ) ORDER BY user_id, plan_id', Db::table( 'plan_assignments' ), AssignmentStatus::ACTIVE->value, AssignmentStatus::GRACE->value, $now, $now );
		foreach ( $open as $row ) {
			if ( ! $this->plan_has( (int) $row['plan_id'], $course_id ) ) {
				continue;
			}
			++$out['plans'];
			try {
				foreach ( $grants->grant_many( 0, (int) $row['user_id'], array( $course_id ), GrantSource::PLAN, Actor::job() ) as $result ) {
					$grants->apply_expiry( $result, null === $row['ends_at'] ? null : (string) $row['ends_at'] );
					$out['granted'] += in_array( $result->outcome, array( GrantOutcome::CREATED, GrantOutcome::REACTIVATED ), true ) ? 1 : 0;
				}
			} catch ( DomainError $e ) {
				unset( $e );
			}
		}
		$by_org = array();
		foreach ( Db::col( 'SELECT oc.org_id FROM %i oc JOIN %i o ON o.id = oc.org_id WHERE oc.course_id = %d AND o.status = %d ORDER BY oc.org_id', Db::table( 'org_catalogue' ), Db::table( 'orgs' ), $course_id, OrgStatus::ACTIVE->value ) as $org_id ) {
			$learners = Services::member_repo()->learner_ids( (int) $org_id );
			if ( array() !== $learners ) {
				$by_org[ (int) $org_id ] = $learners;
			}
		}
		if ( array() !== $by_org ) {
			$out['orgs']     = count( $by_org );
			$change          = Services::programme()->apply_many( $by_org, Actor::job() );
			$out['granted'] += $change->grants_added;
		}
		do_action( 'rooster_lms_course_launched', $course_id );
		return $out;
	}

	private function plan_has( int $plan_id, int $course_id ): bool {
		if ( ! isset( $this->plan_courses[ $plan_id ] ) ) {
			$this->plan_courses[ $plan_id ] = array_fill_keys( Services::plan_repo()->course_ids( $plan_id ), true );
		}
		return isset( $this->plan_courses[ $plan_id ][ $course_id ] );
	}
}
