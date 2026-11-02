<?php

namespace RoosterLMS\Live;

use RoosterLMS\Data\Db;
use RoosterLMS\Jobs\Runs;

defined( 'ABSPATH' ) || exit;

final class EndedSweep {

	public const HOOK = 'rooster_lms_live_ended_sweep';

	public const INTERVAL = 600;

	public const BATCH = 200;

	public const MARK_OPTION = 'rooster_lms_live_ended_mark';

	public const FLAG_OPTION = 'rooster_lms_live_ended_sweep';

	public const ENDED = 'rooster_lms_live_occurrence_ended';

	public function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 0 );
		add_action( 'action_scheduler_init', array( self::class, 'maybe_schedule' ), 20 );
		add_action( 'rooster_lms_live_phase_changed', array( self::class, 'phase_changed' ), 20, 3 );
	}

	public static function phase_changed( $occurrence_id, $session_id, $phase ): void {
		if ( Phase::ENDED->slug() === $phase && (int) $occurrence_id > 0 ) {
			self::fire( (int) $occurrence_id, (int) $session_id, 'trainer' );
		}
	}

	public static function maybe_schedule(): void {
		if ( ! has_action( self::ENDED ) || '1' === get_option( self::FLAG_OPTION, '' ) ) {
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), Runs::GROUP ) ) {
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK, array(), Runs::GROUP, true );
		}
		update_option( self::FLAG_OPTION, '1', true );
	}

	public static function uninstall(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), Runs::GROUP );
		}
		delete_option( self::FLAG_OPTION );
	}

	public static function run( ?\DateTimeImmutable $now = null ): int {
		if ( ! has_action( self::ENDED ) ) {
			self::uninstall();
			return 0;
		}
		$now   = $now ?? PhaseService::now();
		$now_s = SessionRepository::utc( $now );
		$mark  = explode( '|', (string) get_option( self::MARK_OPTION, '' ) );
		if ( 2 !== count( $mark ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $mark[0] ) ) {
			update_option( self::MARK_OPTION, $now_s . '|0', false );
			return 0;
		}
		$since = $mark[0];
		$after = (int) $mark[1];
		$from = SessionRepository::utc( ( new \DateTimeImmutable( $since, new \DateTimeZone( 'UTC' ) ) )->modify( '-1 day -1 minute' ) );
		$rows = Db::rows(

				'SELECT o.id, o.session_id, o.ends_at FROM %i o JOIN %i s ON s.id = o.session_id
				WHERE o.state = %d AND o.starts_at >= %s AND o.starts_at <= %s AND o.ends_at <= %s
				AND ( o.ends_at > %s OR ( o.ends_at = %s AND o.id > %d ) ) AND s.state = %d
				ORDER BY o.ends_at, o.id LIMIT %d /* outside-tx */',
				Db::table( 'live_occurrences' ),
				Db::table( 'live_sessions' ),
				Occurrence::SCHEDULED,
				$from,
				$now_s,
				$now_s,
				$since,
				$since,
				$after,
				SessionState::ACTIVE->value,
				self::BATCH

		);
		foreach ( $rows as $row ) {
			self::fire( (int) $row['id'], (int) $row['session_id'], 'clock' );
		}
		if ( count( $rows ) === self::BATCH ) {
			$last = end( $rows );
			update_option( self::MARK_OPTION, (string) $last['ends_at'] . '|' . (int) $last['id'], false );
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time(), self::HOOK, array(), Runs::GROUP, false );
			}
		} else {
			update_option( self::MARK_OPTION, $now_s . '|0', false );
		}
		return count( $rows );
	}

	private static function fire( int $occurrence_id, int $session_id, string $by ): void {
		do_action( 'rooster_lms_live_occurrence_ended', $occurrence_id, $session_id, $by );
	}
}
