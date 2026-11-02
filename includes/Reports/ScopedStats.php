<?php

namespace RoosterLMS\Reports;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Orgs\Branch;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class ScopedStats {

	private const SUMS = 'COUNT(*) AS assigned, COALESCE(SUM(p.status = 0), 0) AS not_started, COALESCE(SUM(p.status = 1), 0) AS in_progress, COALESCE(SUM(p.status = 2), 0) AS completed';

	public static function per_course( OrgScope $scope, int $org_id, array $course_ids = array() ): array {
		$stored = UnitRollup::per_course( $org_id, self::roots( $scope, $org_id ), $course_ids, $scope->multi_unit( $org_id ) );
		if ( null !== $stored ) {
			ksort( $stored );
			return $stored;
		}
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT g.course_id, ' . self::SUMS . ' ' )->add( self::from( $scope, $org_id, $course_ids ) )->add( ' GROUP BY g.course_id ORDER BY g.course_id' ) ) as $row ) {
			$out[ (int) $row['course_id'] ] = array(
				'assigned'    => (int) $row['assigned'],
				'not_started' => (int) $row['not_started'],
				'in_progress' => (int) $row['in_progress'],
				'completed'   => (int) $row['completed'],
			);
		}
		return $out;
	}

	public static function totals( OrgScope $scope, int $org_id, array $course_ids = array() ): ReportCounts {
		$stored = UnitRollup::totals( $org_id, self::roots( $scope, $org_id ), $course_ids, $scope->multi_unit( $org_id ) );
		if ( null !== $stored ) {
			return $stored;
		}
		$row = Db::row( SqlPart::of( 'SELECT ' . self::SUMS . ' ' )->add( self::from( $scope, $org_id, $course_ids ) ) );
		return new ReportCounts( (int) ( $row['assigned'] ?? 0 ), (int) ( $row['not_started'] ?? 0 ), (int) ( $row['in_progress'] ?? 0 ), (int) ( $row['completed'] ?? 0 ) );
	}

	private static function roots( OrgScope $scope, int $org_id ): array {
		return UnitRollup::roots( $org_id, $scope->unit_scope( $org_id, OrgScope::REPORT_MASK ) );
	}

	private static function from( OrgScope $scope, int $org_id, array $course_ids ): SqlPart {
		global $wpdb;
		$source = $scope->multi_unit( $org_id ) ? Branch::source( $scope, $org_id, OrgScope::REPORT_MASK ) : null;
		if ( null === $source ) {
			return SqlPart::of(
				'FROM %i g
				JOIN %i m ON m.org_id = g.org_id AND m.user_id = g.user_id AND m.left_at IS NULL
				JOIN %i e ON e.user_id = g.user_id AND e.course_id = g.course_id
				JOIN %i p ON p.user_id = g.user_id AND p.course_id = g.course_id AND p.cycle = e.cycle
				WHERE g.org_id = %d AND g.revoked_at IS NULL',
				Db::table( 'grants' ),
				Db::table( 'org_members' ),
				Db::table( 'enrolments' ),
				Db::table( 'progress' ),
				$org_id
			)->add( SqlPart::and_in( 'g.course_id', CourseRepository::ids( $course_ids ) ) )->add( $scope->member_where( $org_id, 'm', OrgScope::REPORT_MASK ) );
		}
		return SqlPart::of( 'FROM' )->add( $source )->add( SqlPart::of(
			' STRAIGHT_JOIN %i g ON g.org_id = %d AND g.user_id = rls.user_id AND g.revoked_at IS NULL
			JOIN %i e ON e.user_id = g.user_id AND e.course_id = g.course_id
			JOIN %i p ON p.user_id = g.user_id AND p.course_id = g.course_id AND p.cycle = e.cycle
			WHERE 1 = 1',
			Db::table( 'grants' ),
			$org_id,
			Db::table( 'enrolments' ),
			Db::table( 'progress' )
		) )->add( SqlPart::and_in( 'g.course_id', CourseRepository::ids( $course_ids ) ) );
	}
}
