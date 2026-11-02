<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\EndedSweep;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Phase;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class AttendanceCertificates {

	public const FLAG_OPTION = 'rooster_lms_attendance_certs';

	public const INLINE_MAX = 50;

	private static bool $registered = false;

	private static bool $listening = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_live_session_changed', array( self::class, 'session_changed' ), 30, 2 );
		if ( self::enabled() ) {
			self::listen();
		}
	}

	public static function enabled(): bool {
		return '1' === (string) get_option( self::FLAG_OPTION, '0' );
	}

	public static function listen(): void {
		if ( self::$listening ) {
			return;
		}
		self::$listening = true;
		add_action( EndedSweep::ENDED, array( self::class, 'on_occurrence_ended' ), 10, 3 );
		add_action( 'rooster_lms_attendance_marked', array( self::class, 'on_attendance_marked' ), 10, 3 );
		add_action( 'rooster_lms_live_occurrence_cancelled', array( self::class, 'on_occurrence_cancelled' ), 10, 2 );
	}

	public static function unlisten(): void {
		if ( ! self::$listening ) {
			return;
		}
		self::$listening = false;
		remove_action( EndedSweep::ENDED, array( self::class, 'on_occurrence_ended' ), 10 );
		remove_action( 'rooster_lms_attendance_marked', array( self::class, 'on_attendance_marked' ), 10 );
		remove_action( 'rooster_lms_live_occurrence_cancelled', array( self::class, 'on_occurrence_cancelled' ), 10 );
	}

	public static function session_changed( $session_id, $change = '' ): void {
		unset( $session_id, $change );
		self::refresh_flag();
	}

	public static function refresh_flag(): bool {
		$n  = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE certificate_tpl_id IS NOT NULL AND state = %d', Db::table( 'live_sessions' ), SessionState::ACTIVE->value );
		$on = $n > 0;
		if ( ( $on ? '1' : '0' ) !== (string) get_option( self::FLAG_OPTION, '' ) ) {
			update_option( self::FLAG_OPTION, $on ? '1' : '0', true );
		}
		if ( $on ) {
			self::listen();
			if ( did_action( 'action_scheduler_init' ) > 0 ) {
				EndedSweep::maybe_schedule();
			}
		}
		return $on;
	}

	public static function on_occurrence_ended( $occurrence_id, $session_id = 0, $by = '' ): void {
		unset( $by );
		$occurrence_id = (int) $occurrence_id;
		$o             = $occurrence_id > 0 ? Services::live_session_repo()->occurrence( $occurrence_id ) : null;
		$s             = null === $o ? null : Services::live_session_repo()->get( $o->session_id > 0 ? $o->session_id : (int) $session_id );
		if ( null === $o || null === $s || ! $s->has_certificate() || ! $s->is_active() || $o->is_cancelled() ) {
			return;
		}
		try {
			if ( CertificateRule::EACH_DATE === $s->certificate_rule ) {
				Services::certificates()->queue_attendance_run( array( 'occurrence_id' => $o->id ), Actor::system() );
			} elseif ( self::is_last_date( $s->id, $o ) ) {
				Services::certificates()->queue_attendance_run( array( 'session_id' => $s->id ), Actor::system() );
			}
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}

	public static function on_attendance_marked( $occurrence_id, $user_ids = array(), $status = 0 ): void {
		if ( ! CertificateService::attended( $status ) || ! is_array( $user_ids ) || array() === $user_ids ) {
			return;
		}
		$occurrence_id = (int) $occurrence_id;
		$o             = $occurrence_id > 0 ? Services::live_session_repo()->occurrence( $occurrence_id ) : null;
		$s             = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
		if ( null === $o || null === $s || ! $s->has_certificate() || ! $s->is_active() || $o->is_cancelled() || ! self::has_ended( $o ) ) {
			return;
		}
		$users = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $u ): bool => $u > 0 ) ) );
		if ( CertificateRule::EACH_DATE === $s->certificate_rule ) {
			$kind   = CertificateKind::OCCURRENCE;
			$source = $o->id;
			$target = array( 'occurrence_id' => $o->id );
		} else {
			if ( ! self::series_over( $s->id ) ) {
				return;
			}
			$kind   = CertificateKind::SERIES;
			$source = $s->id;
			$target = array( 'session_id' => $s->id );
		}
		try {
			if ( count( $users ) > self::INLINE_MAX ) {
				Services::certificates()->queue_attendance_run( $target, Actor::system() );
				return;
			}
			foreach ( $users as $user_id ) {
				Services::certificates()->issue_attendance( $user_id, $kind, $source, Actor::system() );
			}
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}

	public static function on_occurrence_cancelled( $occurrence_id, $session_id = 0 ): void {
		unset( $occurrence_id );
		$s = (int) $session_id > 0 ? Services::live_session_repo()->get( (int) $session_id ) : null;
		if ( null === $s || ! $s->has_certificate() || ! $s->is_active() || CertificateRule::SERIES !== $s->certificate_rule || ! self::series_over( $s->id ) ) {
			return;
		}
		try {
			Services::certificates()->queue_attendance_run( array( 'session_id' => $s->id ), Actor::system() );
		} catch ( DomainError $e ) {
			unset( $e );
		}
	}

	private static function series_over( int $session_id ): bool {
		$total = Db::row( 'SELECT COUNT(*) AS total, SUM( ends_at > %s ) AS ahead FROM %i WHERE session_id = %d AND state = %d', Clock::now(), Db::table( 'live_occurrences' ), $session_id, Occurrence::SCHEDULED );
		return (int) ( $total['total'] ?? 0 ) > 0 && 0 === (int) ( $total['ahead'] ?? 0 );
	}

	private static function has_ended( Occurrence $o ): bool {
		return $o->end()->getTimestamp() <= Clock::timestamp() || Phase::ENDED === $o->phase || Phase::RECORDED === $o->phase;
	}

	private static function is_last_date( int $session_id, Occurrence $o ): bool {
		$later = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE session_id = %d AND state = %d AND ( ends_at > %s OR ( ends_at = %s AND id > %d ) )', Db::table( 'live_occurrences' ), $session_id, Occurrence::SCHEDULED, $o->ends_at, $o->ends_at, $o->id );
		return 0 === $later;
	}
}
