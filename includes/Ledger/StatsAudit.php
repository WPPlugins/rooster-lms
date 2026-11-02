<?php

namespace RoosterLMS\Ledger;

use RoosterLMS\Data\Db;
use RoosterLMS\Enrolment\GrantSource;

defined( 'ABSPATH' ) || exit;

final class StatsAudit {

	public function expected_course( int $course_id ): array {
		$row = Db::row(

				'SELECT COUNT(*) AS learners, COALESCE(SUM(p.status = 1), 0) AS in_progress, COALESCE(SUM(p.status = 2), 0) AS completions
				FROM %i e
				JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle
				WHERE e.course_id = %d AND e.status = 1
					AND ( NOT EXISTS ( SELECT 1 FROM %i g WHERE g.user_id = e.user_id AND g.course_id = e.course_id AND g.revoked_at IS NULL )
						OR EXISTS ( SELECT 1 FROM %i g WHERE g.user_id = e.user_id AND g.course_id = e.course_id AND g.revoked_at IS NULL AND ( g.sources & %d ) <> 0 ) )',
				Db::table( 'enrolments' ),
				Db::table( 'progress' ),
				$course_id,
				Db::table( 'grants' ),
				Db::table( 'grants' ),
				0xFFFF & ~GrantSource::STAFF->value

		);
		return array(
			'learners'    => (int) ( $row['learners'] ?? 0 ),
			'in_progress' => (int) ( $row['in_progress'] ?? 0 ),
			'completions' => (int) ( $row['completions'] ?? 0 ),
		);
	}

	public function expected_org( int $org_id, int $course_id ): array {
		$row = Db::row(

				'SELECT COUNT(*) AS assigned, COALESCE(SUM(p.status = 0), 0) AS not_started,
					COALESCE(SUM(p.status = 1), 0) AS in_progress, COALESCE(SUM(p.status = 2), 0) AS completed
				FROM %i g
				JOIN %i e ON e.user_id = g.user_id AND e.course_id = g.course_id
				JOIN %i p ON p.user_id = g.user_id AND p.course_id = g.course_id AND p.cycle = e.cycle
				WHERE g.org_id = %d AND g.course_id = %d AND g.revoked_at IS NULL',
				Db::table( 'grants' ),
				Db::table( 'enrolments' ),
				Db::table( 'progress' ),
				$org_id,
				$course_id

		);
		return array(
			'assigned'    => (int) ( $row['assigned'] ?? 0 ),
			'not_started' => (int) ( $row['not_started'] ?? 0 ),
			'in_progress' => (int) ( $row['in_progress'] ?? 0 ),
			'completed'   => (int) ( $row['completed'] ?? 0 ),
		);
	}

	public function actual_course( int $course_id ): array {
		$row = Db::row( 'SELECT learners, in_progress, completions FROM %i WHERE course_id = %d', Db::table( 'course_stats' ), $course_id );
		return array(
			'learners'    => (int) ( $row['learners'] ?? 0 ),
			'in_progress' => (int) ( $row['in_progress'] ?? 0 ),
			'completions' => (int) ( $row['completions'] ?? 0 ),
		);
	}

	public function actual_org( int $org_id, int $course_id ): array {
		$row = Db::row( 'SELECT assigned, not_started, in_progress, completed FROM %i WHERE org_id = %d AND course_id = %d', Db::table( 'org_course_stats' ), $org_id, $course_id );
		return array(
			'assigned'    => (int) ( $row['assigned'] ?? 0 ),
			'not_started' => (int) ( $row['not_started'] ?? 0 ),
			'in_progress' => (int) ( $row['in_progress'] ?? 0 ),
			'completed'   => (int) ( $row['completed'] ?? 0 ),
		);
	}
}
