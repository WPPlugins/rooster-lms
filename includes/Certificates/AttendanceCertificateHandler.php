<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Phase;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class AttendanceCertificateHandler implements RunHandler {

	public const BATCH = 200;

	public const KIND = 'attendance_certs';

	public function kind(): string {
		return self::KIND;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		$session_id    = (int) ( $run->options['session_id'] ?? 0 );
		$occurrence_id = (int) ( $run->options['occurrence_id'] ?? 0 );
		$after         = (int) ( $cursor['after'] ?? 0 );
		$after_occ     = (int) ( $cursor['occ'] ?? 0 );
		if ( $session_id <= 0 && $occurrence_id > 0 ) {
			$session_id = (int) ( Services::live_session_repo()->occurrence( $occurrence_id )?->session_id ?? 0 );
		}
		$session = $session_id > 0 ? Services::live_session_repo()->get( $session_id ) : null;
		if ( null === $session ) {
			return null;
		}
		$present = AttendanceStatus::PRESENT->value;
		$late    = AttendanceStatus::LATE->value;
		$kind    = $session->certificate_rule->kind();
		if ( CertificateKind::OCCURRENCE === $kind && $occurrence_id > 0 ) {
			$rows = Db::rows(

					'SELECT a.occurrence_id, a.user_id FROM %i a
					LEFT JOIN %i c ON c.kind = %d AND c.source_id = a.occurrence_id AND c.user_id = a.user_id
					WHERE a.occurrence_id = %d AND a.status IN (%d, %d) AND c.id IS NULL AND a.user_id > %d
					ORDER BY a.user_id LIMIT %d',
					Db::table( 'attendance' ),
					Db::table( 'certificates' ),
					$kind->value,
					$occurrence_id,
					$present,
					$late,
					$after,
					self::BATCH

			);
		} elseif ( CertificateKind::OCCURRENCE === $kind ) {
			$rows = Db::rows(

					'SELECT a.occurrence_id, a.user_id FROM %i a
					JOIN %i o ON o.id = a.occurrence_id AND o.session_id = %d AND o.state = %d AND ( o.ends_at <= %s OR o.phase IN (%d, %d) )
					LEFT JOIN %i c ON c.kind = %d AND c.source_id = a.occurrence_id AND c.user_id = a.user_id
					WHERE a.status IN (%d, %d) AND c.id IS NULL AND ( a.occurrence_id > %d OR ( a.occurrence_id = %d AND a.user_id > %d ) )
					ORDER BY a.occurrence_id, a.user_id LIMIT %d',
					Db::table( 'attendance' ),
					Db::table( 'live_occurrences' ),
					$session_id,
					Occurrence::SCHEDULED,
					Clock::now(),
					Phase::ENDED->value,
					Phase::RECORDED->value,
					Db::table( 'certificates' ),
					$kind->value,
					$present,
					$late,
					$after_occ,
					$after_occ,
					$after,
					self::BATCH

			);
		} else {
			$rows = Db::rows(

					'SELECT %d AS occurrence_id, a.user_id FROM %i a
					JOIN %i o ON o.id = a.occurrence_id AND o.session_id = %d AND o.state = %d
					LEFT JOIN %i c ON c.kind = %d AND c.source_id = %d AND c.user_id = a.user_id
					WHERE a.status IN (%d, %d) AND c.id IS NULL AND a.user_id > %d
					GROUP BY a.user_id ORDER BY a.user_id LIMIT %d',
					0,
					Db::table( 'attendance' ),
					Db::table( 'live_occurrences' ),
					$session_id,
					Occurrence::SCHEDULED,
					Db::table( 'certificates' ),
					$kind->value,
					$session_id,
					$present,
					$late,
					$after,
					self::BATCH

			);
		}
		$last     = $after;
		$last_occ = $after_occ;
		$done     = 0;
		$issued   = 0;
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline && $done > 0 ) {
				break;
			}
			++$done;
			$last     = (int) $row['user_id'];
			$last_occ = (int) $row['occurrence_id'];
			$source   = CertificateKind::OCCURRENCE === $kind ? $last_occ : $session_id;
			if ( null !== Services::certificates()->issue_attendance( $last, $kind, $source, Actor::job() ) ) {
				++$issued;
			}
		}
		if ( $issued > 0 ) {
			Services::runs()->add_totals( $run->id, array( 'issued' => $issued ) );
		}
		if ( array() === $rows || ( count( $rows ) < self::BATCH && $done === count( $rows ) ) ) {
			return null;
		}
		return array(
			'after' => $last,
			'occ'   => $last_occ,
		);
	}

	public function finish( Run $run, RunStatus $status ): void {
		unset( $run, $status );
	}
}
