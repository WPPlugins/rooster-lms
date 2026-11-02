<?php

namespace RoosterLMS\Plans;

use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PlanLifecycle {

	public const REMINDERS = array(
		30 => 1,
		7  => 2,
		1  => 4,
	);

	public const BATCH = 200;

	public static function grace_days(): int {
		return max( 0, min( 90, (int) Settings::get( 'plan_grace_days' ) ) );
	}

	public function run( int $limit = self::BATCH ): array {
		$out   = array(
			'graced'    => 0,
			'lapsed'    => 0,
			'suspended' => 0,
			'reminded'  => 0,
		);
		$now   = Clock::now();
		$actor = Actor::job();
		foreach ( Db::rows( 'SELECT /* outside-tx */ id, ends_at FROM %i WHERE status = %d AND ends_at IS NOT NULL AND ends_at <= %s ORDER BY ends_at, id LIMIT %d', Db::table( 'plan_assignments' ), AssignmentStatus::ACTIVE->value, $now, max( 1, $limit ) ) as $row ) {
			$grace = gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $row['ends_at'] . ' UTC' ) + self::grace_days() * DAY_IN_SECONDS );
			if ( Services::plan_assignments()->enter_grace( (int) $row['id'], $grace, $actor ) ) {
				++$out['graced'];
			}
		}
		foreach ( Db::rows( 'SELECT /* outside-tx */ id FROM %i WHERE status = %d AND grace_ends_at IS NOT NULL AND grace_ends_at <= %s ORDER BY grace_ends_at, id LIMIT %d', Db::table( 'plan_assignments' ), AssignmentStatus::GRACE->value, $now, max( 1, $limit ) ) as $row ) {
			$before = (int) Db::value( 'SELECT /* outside-tx */ status FROM %i WHERE id = %d', Db::table( 'plan_assignments' ), (int) $row['id'] );
			$n      = Services::plan_assignments()->lapse( (int) $row['id'], $actor );
			if ( AssignmentStatus::GRACE->value === $before && AssignmentStatus::LAPSED === Services::plan_repo()->assignment( (int) $row['id'] )?->status ) {
				++$out['lapsed'];
			}
			$out['suspended'] += $n;
		}
		foreach ( $this->due_reminders( $limit ) as $due ) {
			if ( $this->mark_reminded( $due['assignment']->id, $due['days'] ) ) {
				++$out['reminded'];
			}
		}
		return $out;
	}

	public function due_reminders( int $limit = self::BATCH ): array {
		$now     = Clock::timestamp();
		$horizon = gmdate( 'Y-m-d H:i:s', $now + max( array_keys( self::REMINDERS ) ) * DAY_IN_SECONDS );
		$rows    = Db::rows( 'SELECT /* outside-tx */ * FROM %i WHERE status = %d AND ends_at IS NOT NULL AND ends_at > %s AND ends_at <= %s AND source <> %d ORDER BY ends_at, id LIMIT %d', Db::table( 'plan_assignments' ), AssignmentStatus::ACTIVE->value, gmdate( 'Y-m-d H:i:s', $now ), $horizon, AssignmentSource::SUBSCRIPTION->value, max( 1, $limit ) );
		$out     = array();
		foreach ( $rows as $row ) {
			$a    = PlanAssignment::from_row( $row );
			$left = (int) strtotime( (string) $a->ends_at . ' UTC' ) - $now;
			$days = 0;
			foreach ( self::REMINDERS as $threshold => $bit ) {
				if ( $left <= $threshold * DAY_IN_SECONDS ) {
					$days = $threshold;
				}
			}
			if ( $days > 0 && 0 === ( $a->reminded & self::REMINDERS[ $days ] ) ) {
				$out[] = array(
					'assignment' => $a,
					'days'       => $days,
				);
			}
		}
		return $out;
	}

	public function mark_reminded( int $assignment_id, int $days ): bool {
		if ( ! isset( self::REMINDERS[ $days ] ) ) {
			return false;
		}
		$bits = 0;
		foreach ( self::REMINDERS as $threshold => $bit ) {
			if ( $threshold >= $days ) {
				$bits |= $bit;
			}
		}
		return (bool) Transaction::run(
			static function () use ( $assignment_id, $days, $bits ): bool {
			$row = Db::row( 'SELECT org_id, user_id, reminded FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $assignment_id );
				if ( null === $row || 0 !== ( (int) $row['reminded'] & self::REMINDERS[ $days ] ) ) {
					return false;
				}
				Db::query( 'UPDATE %i SET reminded = reminded | %d WHERE id = %d', Db::table( 'plan_assignments' ), $bits, $assignment_id );
				$org_id  = (int) $row['org_id'];
				$user_id = (int) $row['user_id'];
				Transaction::after_commit(
					static function () use ( $assignment_id, $days, $org_id, $user_id ): void {
						do_action( 'rooster_lms_plan_expiring', $assignment_id, $days, $org_id, $user_id );
					}
				);
				return true;
			}
		);
	}
}
