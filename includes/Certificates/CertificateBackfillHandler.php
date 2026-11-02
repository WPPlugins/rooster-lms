<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CertificateBackfillHandler implements RunHandler {

	private const BATCH = 200;

	public function kind(): string {
		return 'certificates';
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		$course_id = (int) ( $run->options['course_id'] ?? 0 );
		$after     = (int) ( $cursor['after'] ?? 0 );
		if ( $course_id <= 0 ) {
			return null;
		}
		$rows   = Db::rows(

				'SELECT p.user_id, p.cycle FROM %i p
				JOIN %i e ON e.user_id = p.user_id AND e.course_id = p.course_id AND e.cycle = p.cycle
				LEFT JOIN %i c ON c.user_id = p.user_id AND c.course_id = p.course_id AND c.cycle = p.cycle AND c.kind = %d AND c.source_id = 0
				WHERE p.course_id = %d AND p.status = %d AND c.id IS NULL AND p.user_id > %d
				ORDER BY p.user_id LIMIT %d',
				Db::table( 'progress' ),
				Db::table( 'enrolments' ),
				Db::table( 'certificates' ),
				CertificateKind::COURSE->value,
				$course_id,
				ProgressStatus::COMPLETED->value,
				$after,
				self::BATCH

		);
		$last   = $after;
		$issued = 0;
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline && $last > $after ) {
				break;
			}
			$last = (int) $row['user_id'];
			if ( null !== Services::certificates()->issue( $last, $course_id, (int) $row['cycle'], Actor::job() ) ) {
				++$issued;
			}
		}
		if ( $issued > 0 ) {
			Services::runs()->add_totals( $run->id, array( 'issued' => $issued ) );
		}
		if ( array() === $rows || ( count( $rows ) < self::BATCH && $last === (int) $rows[ count( $rows ) - 1 ]['user_id'] ) ) {
			return null;
		}
		return array( 'after' => $last );
	}

	public function finish( Run $run, RunStatus $status ): void {
		unset( $run, $status );
	}
}
