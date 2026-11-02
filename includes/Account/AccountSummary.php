<?php

namespace RoosterLMS\Account;

use RoosterLMS\Certificates\Certificate;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class AccountSummary {

	public static function counts( int $user_id ): array {
		$out  = array(
			'enrolled'    => 0,
			'not_started' => 0,
			'in_progress' => 0,
			'completed'   => 0,
		);
		$rows = Db::rows(

				'SELECT p.status, COUNT(*) AS n FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.user_id = %d AND e.status = %d GROUP BY p.status',
				Db::table( 'enrolments' ),
				Db::table( 'progress' ),
				$user_id,
				EnrolmentStatus::ACTIVE->value

		);
		foreach ( $rows as $row ) {
			$n                      = (int) $row['n'];
			$out['enrolled']       += $n;
			$status                 = ProgressStatus::tryFrom( (int) $row['status'] ) ?? ProgressStatus::NOT_STARTED;
			$out[ $status->slug() ] = ( $out[ $status->slug() ] ?? 0 ) + $n;
		}
		return $out;
	}

	public static function certificates( int $user_id, int $limit = 3 ): array {
		$rows  = Db::rows(

				'SELECT c.*, ( SELECT COUNT(*) FROM %i t WHERE t.user_id = %d AND t.revoked_at IS NULL ) AS rl_total FROM %i c WHERE c.user_id = %d AND c.revoked_at IS NULL ORDER BY c.id DESC LIMIT %d',
				Db::table( 'certificates' ),
				$user_id,
				Db::table( 'certificates' ),
				$user_id,
				max( 1, $limit )

		);
		$total = array() === $rows ? 0 : (int) $rows[0]['rl_total'];
		return array(
			'total'  => $total,
			'latest' => array_map( array( Certificate::class, 'from_row' ), $rows ),
		);
	}

	public static function ending( int $user_id, int $days = 30 ): array {
		$now  = Clock::now();
		$then = gmdate( 'Y-m-d H:i:s', Clock::timestamp() + $days * DAY_IN_SECONDS );
		$out  = array();
		foreach (
			Db::rows(

					'SELECT course_id, access_until FROM %i WHERE user_id = %d AND status = %d AND access_until IS NOT NULL AND access_until >= %s AND access_until <= %s ORDER BY access_until, course_id LIMIT 5',
					Db::table( 'enrolments' ),
					$user_id,
					EnrolmentStatus::ACTIVE->value,
					$now,
					$then

			) as $row
		) {
			$out[ (int) $row['course_id'] ] = (string) $row['access_until'];
		}
		return $out;
	}
}
