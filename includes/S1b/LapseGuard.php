<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Domain\Services;
use RoosterLMS\Plans\AssignmentStatus;
use RoosterLMS\Plans\PlanAssignment;

defined( 'ABSPATH' ) || exit;

final class LapseGuard {

	private static bool $running = false;

	public static function on_programme_changed( $org_id, $user_id = 0, $added = array(), $removed = array() ): void {
		unset( $user_id, $removed );
		$org_id = (int) $org_id;
		$added  = array_map( 'intval', is_array( $added ) ? $added : array() );
		if ( self::$running || $org_id <= 0 || array() === $added ) {
			return;
		}
		$lapsed = self::lapsed( $org_id );
		if ( null === $lapsed ) {
			return;
		}
		if ( array() === array_intersect( $added, Services::plan_repo()->course_ids( $lapsed->plan_id ) ) ) {
			return;
		}
		self::$running = true;
		try {
			Services::plan_assignments()->suspend_access( $lapsed->id );
		} finally {
			self::$running = false;
		}
	}

	public static function lapsed( int $org_id ): ?PlanAssignment {
		if ( null !== Services::plan_repo()->open_for_org( $org_id ) ) {
			return null;
		}
		$history = Services::plan_repo()->history( $org_id );
		return isset( $history[0] ) && AssignmentStatus::LAPSED === $history[0]->status ? $history[0] : null;
	}
}
