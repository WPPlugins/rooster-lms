<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Phase;
use RoosterLMS\Live\SessionState;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class CertificateService {

	private const CODE_TRIES = 3;

	public function issue( int $user_id, int $course_id, int $cycle, Actor $actor ): ?Certificate {
		if ( ! $actor->is_trusted() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $user_id <= 0 || $course_id <= 0 || $cycle <= 0 ) {
			return null;
		}
		$known = Services::course_repo()->get( $course_id );
		if ( null === $known || null === $known->certificate_tpl_id ) {
			return null;
		}
		$hold = (bool) apply_filters( 'rooster_lms_certificate_hold', false, $user_id, $course_id, $cycle );
		$id   = (int) Transaction::run(
			function () use ( $user_id, $course_id, $cycle, $actor, $hold ): int {
			Services::people()->lock( $user_id );
				$course = Db::row( 'SELECT certificate_tpl_id FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'courses' ), $course_id );
				if ( null === $course || null === $course['certificate_tpl_id'] ) {
					return 0;
				}
				$orgs     = Db::col( 'SELECT org_id FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL ORDER BY org_id LOCK IN SHARE MODE', Db::table( 'grants' ), $user_id, $course_id );
				$progress = Db::row( 'SELECT status, completed_at, expires_at FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d LOCK IN SHARE MODE', Db::table( 'progress' ), $user_id, $course_id, $cycle );
				if ( null === $progress || ProgressStatus::COMPLETED->value !== (int) $progress['status'] ) {
					return 0;
				}
				$existing = Db::value( 'SELECT id FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d AND kind = %d AND source_id = 0 FOR UPDATE', Db::table( 'certificates' ), $user_id, $course_id, $cycle, CertificateKind::COURSE->value );
				if ( null !== $existing ) {
					return (int) $existing;
				}
				$org = $this->course_org( $user_id, $course_id, $cycle, $orgs );
				$issued   = null !== $progress['completed_at'] ? (string) $progress['completed_at'] : Transaction::now();
				$template = (int) $course['certificate_tpl_id'];
				$expires  = null === $progress['expires_at'] ? null : (string) $progress['expires_at'];
				$id       = $this->insert( $user_id, $course_id, $cycle, $org, $template, $issued, $expires, CertificateKind::COURSE, 0 );
				if ( $hold ) {
					Db::query( 'UPDATE %i SET revoked_at = %s WHERE id = %d', Db::table( 'certificates' ), Transaction::now(), $id );
					Transaction::after_commit(
						static function () use ( $id, $user_id, $course_id, $cycle ): void {
							do_action( 'rooster_lms_certificate_held', $id, $user_id, $course_id, $cycle );
						}
					);
					return $id;
				}
				( new EventWriter() )->record( new Event( Verb::CERTIFICATE_ISSUED, $actor, $user_id, $course_id, 0, $org, $cycle, null, $id ) );
				Transaction::after_commit(
					static function () use ( $id, $user_id, $course_id, $cycle ): void {
						do_action( 'rooster_lms_certificate_issued', $id, $user_id, $course_id, $cycle );
					}
				);
				return $id;
			}
		);
		return $id > 0 ? Services::certificate_repo()->get( $id ) : null;
	}

	public function issue_attendance( int $user_id, CertificateKind $kind, int $source_id, Actor $actor ): ?Certificate {
		if ( ! $actor->is_trusted() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $user_id <= 0 || $source_id <= 0 || ! $kind->is_attendance() ) {
			return null;
		}
		$occurrence = CertificateKind::OCCURRENCE === $kind ? Services::live_session_repo()->occurrence( $source_id ) : null;
		$session_id = CertificateKind::OCCURRENCE === $kind ? ( null === $occurrence ? 0 : $occurrence->session_id ) : $source_id;
		$known      = $session_id > 0 ? Services::live_session_repo()->get( $session_id ) : null;
		if ( null === $known || null === $known->certificate_tpl_id || ! $known->is_active() || $known->certificate_rule->kind() !== $kind ) {
			return null;
		}
		if ( null !== $occurrence && $occurrence->is_cancelled() ) {
			return null;
		}
		$id = (int) Transaction::run(
			function () use ( $user_id, $kind, $source_id, $session_id, $actor ): int {
			Services::people()->lock( $user_id );
				$now = Transaction::now();
				$s   = Db::row( 'SELECT id, unit_id, course_id, state, certificate_tpl_id, certificate_rule, certificate_min_pct FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'live_sessions' ), $session_id );
				if ( null === $s || null === $s['certificate_tpl_id'] || SessionState::ACTIVE->value !== (int) $s['state'] || ( CertificateRule::tryFrom( (int) $s['certificate_rule'] ) ?? CertificateRule::EACH_DATE )->kind() !== $kind ) {
					return 0;
				}
				if ( CertificateKind::OCCURRENCE === $kind ) {
					$o = Db::row( 'SELECT o.ends_at, o.state, o.phase, a.status FROM %i o LEFT JOIN %i a ON a.occurrence_id = o.id AND a.user_id = %d WHERE o.id = %d AND o.session_id = %d LOCK IN SHARE MODE', Db::table( 'live_occurrences' ), Db::table( 'attendance' ), $user_id, $source_id, $session_id );
					if ( null === $o || Occurrence::SCHEDULED !== (int) $o['state'] || ! self::attended( $o['status'] ) ) {
						return 0;
					}
					$phase = Phase::tryFrom( (int) $o['phase'] ) ?? Phase::SCHEDULED;
					if ( (string) $o['ends_at'] > $now && Phase::ENDED !== $phase && Phase::RECORDED !== $phase ) {
						return 0;
					}
					$issued = (string) $o['ends_at'];
				} else {
					$agg = Db::row(

							'SELECT COUNT(*) AS total, SUM( o.ends_at <= %s ) AS ended, SUM( a.status IN (%d, %d) ) AS attended, MAX( CASE WHEN a.status IN (%d, %d) THEN o.ends_at END ) AS last_attended FROM %i o LEFT JOIN %i a ON a.occurrence_id = o.id AND a.user_id = %d WHERE o.session_id = %d AND o.state = %d LOCK IN SHARE MODE',
							$now,
							AttendanceStatus::PRESENT->value,
							AttendanceStatus::LATE->value,
							AttendanceStatus::PRESENT->value,
							AttendanceStatus::LATE->value,
							Db::table( 'live_occurrences' ),
							Db::table( 'attendance' ),
							$user_id,
							$session_id,
							Occurrence::SCHEDULED

					);
					$total    = (int) ( $agg['total'] ?? 0 );
					$attended = (int) ( $agg['attended'] ?? 0 );
					if ( $total <= 0 || (int) ( $agg['ended'] ?? 0 ) < $total || $attended <= 0 || $attended * 100 < (int) $s['certificate_min_pct'] * $total || null === $agg['last_attended'] ) {
						return 0;
					}
					$issued = (string) $agg['last_attended'];
				}
				$existing = Db::value( 'SELECT id FROM %i WHERE kind = %d AND source_id = %d AND user_id = %d FOR UPDATE', Db::table( 'certificates' ), $kind->value, $source_id, $user_id );
				if ( null !== $existing ) {
					return (int) $existing;
				}
				$course_id = (int) ( $s['course_id'] ?? 0 );
				$org       = $this->attendance_org( $user_id, $course_id, $session_id );
				$id        = $this->insert( $user_id, $course_id, 1, $org, (int) $s['certificate_tpl_id'], $issued, null, $kind, $source_id );
				( new EventWriter() )->record( new Event( Verb::CERTIFICATE_ISSUED, $actor, $user_id, $course_id, (int) ( $s['unit_id'] ?? 0 ), $org, 1, (float) $kind->value, $id ) );
				Transaction::after_commit(
					static function () use ( $id, $user_id, $kind, $source_id ): void {
						do_action( 'rooster_lms_attendance_certificate_issued', $id, $user_id, $kind->value, $source_id );
					}
				);
				return $id;
			}
		);
		return $id > 0 ? Services::certificate_repo()->get( $id ) : null;
	}

	public function queue_attendance_run( array $target, Actor $actor ): Run {
		$occurrence_id = (int) ( $target['occurrence_id'] ?? 0 );
		$session_id    = (int) ( $target['session_id'] ?? 0 );
		if ( $occurrence_id > 0 ) {
			$occurrence = Services::live_session_repo()->occurrence( $occurrence_id );
			if ( null === $occurrence ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			$session_id = $occurrence->session_id;
		}
		$session = Services::live_session_repo()->get( $session_id );
		if ( null === $session ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ( $actor->user_id <= 0 || ! Services::live_visibility()->can_edit( $session, $actor->user_id ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( null === $session->certificate_tpl_id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'certificate_tpl' ) );
		}
		$options = array( 'session_id' => $session->id );
		if ( $occurrence_id > 0 ) {
			$options['occurrence_id'] = $occurrence_id;
		}
		$run = Services::runs()->create( AttendanceCertificateHandler::KIND . ':' . $session->id, $options, $actor );
		Services::runs()->enqueue( $run->id );
		return $run;
	}

	public function revoke( int $id, Actor $actor ): Certificate {
		return $this->set_revoked( $id, true, $actor );
	}

	public function restore( int $id, Actor $actor ): Certificate {
		return $this->set_revoked( $id, false, $actor );
	}

	public function release( int $id, Actor $actor ): Certificate {
		if ( ! $actor->is_trusted() ) {
			Authorize::site_admin( $actor );
		}
		Transaction::run(
			static function () use ( $id, $actor ): void {
			$row = Db::row( 'SELECT user_id, course_id, cycle, org_id, revoked_at, kind FROM %i WHERE id = %d FOR UPDATE', Db::table( 'certificates' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( CertificateKind::COURSE->value !== (int) $row['kind'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
				}
				if ( null === $row['revoked_at'] ) {
					return;
				}
				$user_id   = (int) $row['user_id'];
				$course_id = (int) $row['course_id'];
				$cycle     = (int) $row['cycle'];
				Db::query( 'UPDATE %i SET revoked_at = NULL WHERE id = %d', Db::table( 'certificates' ), $id );
				( new EventWriter() )->record( new Event( Verb::CERTIFICATE_ISSUED, $actor, $user_id, $course_id, 0, (int) $row['org_id'], $cycle, null, $id ) );
				Transaction::after_commit(
					static function () use ( $id, $user_id, $course_id, $cycle ): void {
						do_action( 'rooster_lms_certificate_issued', $id, $user_id, $course_id, $cycle );
					}
				);
			}
		);
		return Services::certificate_repo()->get( $id ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
	}

	public function backfill( int $course_id, Actor $actor ): Run {
		Authorize::site_admin( $actor );
		if ( null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$run = Services::runs()->create( 'certificates:' . $course_id, array( 'course_id' => $course_id ), $actor );
		Services::runs()->enqueue( $run->id );
		return $run;
	}

	public static function attended( $status ): bool {
		return null !== $status && in_array( (int) $status, array( AttendanceStatus::PRESENT->value, AttendanceStatus::LATE->value ), true );
	}

	private function course_org( int $user_id, int $course_id, int $cycle, array $orgs ): int {
		$org = array() === $orgs ? 0 : (int) $orgs[0];
		if ( array() !== $orgs && count( Services::member_repo()->memberships_of( $user_id ) ) > 1 ) {
			$org = Services::steering()->org_for( $user_id, $course_id, $cycle );
		}
		return $org;
	}

	private function attendance_org( int $user_id, int $course_id, int $session_id ): int {
		if ( $course_id > 0 ) {
			$orgs = Db::col( 'SELECT org_id FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL ORDER BY org_id LOCK IN SHARE MODE', Db::table( 'grants' ), $user_id, $course_id );
			return $this->course_org( $user_id, $course_id, 0, $orgs );
		}
		$memberships = array();
		foreach ( Services::member_repo()->memberships_of( $user_id ) as $membership ) {
			$memberships[] = (int) $membership->org_id;
		}
		if ( array() === $memberships ) {
			return 0;
		}
		$common = array_values( array_intersect( Services::live_session_repo()->org_ids( $session_id ), $memberships ) );
		if ( array() !== $common ) {
			sort( $common );
			return (int) $common[0];
		}
		return 1 === count( $memberships ) ? (int) $memberships[0] : 0;
	}

	private function insert( int $user_id, int $course_id, int $cycle, int $org, int $template, string $issued, ?string $expires, CertificateKind $kind, int $source_id ): int {
		$id = 0;
		for ( $try = 1; $try <= self::CODE_TRIES && 0 === $id; $try++ ) {
			$code = CertificateCode::generate();
			try {
				if ( null === $expires ) {
					Db::query( 'INSERT INTO %i (code, user_id, course_id, cycle, org_id, template_id, issued_at, kind, source_id) VALUES (%s, %d, %d, %d, %d, %d, %s, %d, %d)', Db::table( 'certificates' ), $code, $user_id, $course_id, $cycle, $org, $template, $issued, $kind->value, $source_id );
				} else {
					Db::query( 'INSERT INTO %i (code, user_id, course_id, cycle, org_id, template_id, issued_at, expires_at, kind, source_id) VALUES (%s, %d, %d, %d, %d, %d, %s, %s, %d, %d)', Db::table( 'certificates' ), $code, $user_id, $course_id, $cycle, $org, $template, $issued, $expires, $kind->value, $source_id );
				}
				$id = Db::insert_id();
			} catch ( DbError $e ) {
				if ( 1062 !== $e->errno || $try >= self::CODE_TRIES ) {
					throw $e;
				}
			}
		}
		return $id;
	}

	private function set_revoked( int $id, bool $revoke, Actor $actor ): Certificate {
		Authorize::site_admin( $actor );
		Transaction::run(
			static function () use ( $id, $revoke, $actor ): void {
			$row = Db::row( 'SELECT user_id, course_id, cycle, org_id, revoked_at FROM %i WHERE id = %d FOR UPDATE', Db::table( 'certificates' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( ( null !== $row['revoked_at'] ) === $revoke ) {
					return;
				}
				if ( $revoke ) {
					Db::query( 'UPDATE %i SET revoked_at = %s WHERE id = %d', Db::table( 'certificates' ), Transaction::now(), $id );
				} else {
					Db::query( 'UPDATE %i SET revoked_at = NULL WHERE id = %d', Db::table( 'certificates' ), $id );
				}
				( new EventWriter() )->record( new Event( Verb::CERTIFICATE_REVOKED, $actor, (int) $row['user_id'], (int) $row['course_id'], 0, (int) $row['org_id'], (int) $row['cycle'], $revoke ? 1.0 : 0.0, $id ) );
			}
		);
		return Services::certificate_repo()->get( $id ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
	}
}
