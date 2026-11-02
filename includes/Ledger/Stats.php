<?php

namespace RoosterLMS\Ledger;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;

defined( 'ABSPATH' ) || exit;

final class Stats {

	public function course( int $course_id, int $learners, int $in_progress, int $completions ): void {
		if ( $course_id <= 0 || ( 0 === $learners && 0 === $in_progress && 0 === $completions ) ) {
			return;
		}
		Db::delta(

				'INSERT INTO %i (course_id, learners, in_progress, completions, updated_at)
				VALUES (%d, GREATEST(0, %d), GREATEST(0, %d), GREATEST(0, %d), %s)
				ON DUPLICATE KEY UPDATE
					learners = GREATEST(0, CAST(learners AS SIGNED) + %d),
					in_progress = GREATEST(0, CAST(in_progress AS SIGNED) + %d),
					completions = GREATEST(0, CAST(completions AS SIGNED) + %d),
					updated_at = VALUES(updated_at)',
				Db::table( 'course_stats' ),
				$course_id,
				$learners,
				$in_progress,
				$completions,
				Transaction::now(),
				$learners,
				$in_progress,
				$completions

		);
	}

	public function org( array $org_ids, int $course_id, int $assigned, int $not_started, int $in_progress, int $completed, int $user_id = 0 ): void {
		$org_ids = array_values( array_unique( array_filter( array_map( 'intval', $org_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $org_ids || $course_id <= 0 || ( 0 === $assigned && 0 === $not_started && 0 === $in_progress && 0 === $completed ) ) {
			return;
		}
		sort( $org_ids );
		global $wpdb;
		$now  = Transaction::now();
		$rows = array();
		foreach ( $org_ids as $org_id ) {
			$rows[] = SqlPart::of( '(%d, %d, GREATEST(0, %d), GREATEST(0, %d), GREATEST(0, %d), GREATEST(0, %d), %s)', $org_id, $course_id, $assigned, $not_started, $in_progress, $completed, $now );
		}
		Db::delta(
			SqlPart::of( 'INSERT INTO %i (org_id, course_id, assigned, not_started, in_progress, completed, updated_at) VALUES ', Db::table( 'org_course_stats' ) )->add( SqlPart::join( ', ', $rows ) )->add( SqlPart::of(
				' ON DUPLICATE KEY UPDATE
					assigned = GREATEST(0, CAST(assigned AS SIGNED) + %d),
					not_started = GREATEST(0, CAST(not_started AS SIGNED) + %d),
					in_progress = GREATEST(0, CAST(in_progress AS SIGNED) + %d),
					completed = GREATEST(0, CAST(completed AS SIGNED) + %d),
					updated_at = VALUES(updated_at)',
				$assigned,
				$not_started,
				$in_progress,
				$completed
			) )
		);
		if ( $user_id > 0 ) {
			UnitStats::person( $org_ids, $user_id, $course_id, $assigned, $not_started, $in_progress, $completed );
		}
	}

	public function course_rows( array $rows ): void {
		if ( array() === $rows ) {
			return;
		}
		global $wpdb;
		$now    = Transaction::now();
		$values = array();
		foreach ( $rows as $r ) {
			$values[] = SqlPart::of( '(%d, %d, %d, %d, %s)', $r[0], max( 0, $r[1] ), max( 0, $r[2] ), max( 0, $r[3] ), $now );
		}
		Db::delta(
			SqlPart::of( 'INSERT INTO %i (course_id, learners, in_progress, completions, updated_at) VALUES ', Db::table( 'course_stats' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE
				learners = learners + VALUES(learners),
				in_progress = in_progress + VALUES(in_progress),
				completions = completions + VALUES(completions),
				updated_at = VALUES(updated_at)' )
		);
	}

	public function org_rows( array $rows ): void {
		if ( array() === $rows ) {
			return;
		}
		global $wpdb;
		$now    = Transaction::now();
		$values = array();
		foreach ( $rows as $r ) {
			$values[] = SqlPart::of( '(%d, %d, %d, %d, %d, %d, %s)', $r[0], $r[1], max( 0, $r[2] ), max( 0, $r[3] ), max( 0, $r[4] ), max( 0, $r[5] ), $now );
		}
		Db::delta(
			SqlPart::of( 'INSERT INTO %i (org_id, course_id, assigned, not_started, in_progress, completed, updated_at) VALUES ', Db::table( 'org_course_stats' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE
				assigned = assigned + VALUES(assigned),
				not_started = not_started + VALUES(not_started),
				in_progress = in_progress + VALUES(in_progress),
				completed = completed + VALUES(completed),
				updated_at = VALUES(updated_at)' )
		);
	}

	public function deferred(): StatsBatch {
		return new StatsBatch( $this );
	}

	public static function bucket( int $status, int $sign ): array {
		return array(
			0 === $status ? $sign : 0,
			1 === $status ? $sign : 0,
			2 === $status ? $sign : 0,
		);
	}
}
