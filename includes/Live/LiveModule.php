<?php

namespace RoosterLMS\Live;

use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Runs;

defined( 'ABSPATH' ) || exit;

final class LiveModule {

	public const HOOK = 'rooster_lms_live_extend';

	public const INTERVAL = DAY_IN_SECONDS;

	public const BATCH = 100;

	public const BUDGET = 20;

	public const BACKFILL_HOOK = 'rooster_lms_live_eroom_backfill';

	public const BACKFILL_OPTION = 'rooster_lms_live_eroom_backfill';

	public const BACKFILL_BATCH = 50;

	public const EROOM_PLUGIN_DIR = 'eroom-zoom-meetings-webinar/';

	private static bool $registered = false;

	private static array $deleting = array();

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		( new JoinRoute() )->register();
		( new IcsRoute() )->register();
		( new EndedSweep() )->register();
		( new MeetingLinks() )->register();
		add_action( 'init', array( Calendar\CalendarAssets::class, 'register' ), 20 );
		add_action( self::HOOK, array( $this, 'run' ), 10, 1 );
		add_action( self::BACKFILL_HOOK, array( self::class, 'backfill' ), 10, 1 );
		add_action( 'admin_init', array( self::class, 'maybe_backfill' ) );
		add_action( 'activated_plugin', array( self::class, 'plugin_activated' ), 10, 1 );
		add_action( 'before_delete_post', array( self::class, 'before_delete' ), 10, 1 );
		add_action( 'deleted_post', array( self::class, 'deleted' ), 20, 1 );
	}

	public static function install(): void {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( false === has_action( 'action_scheduler_init', array( self::class, 'install' ) ) ) {
				add_action( 'action_scheduler_init', array( self::class, 'install' ) );
			}
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), Runs::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, self::INTERVAL, self::HOOK, array(), Runs::GROUP, true );
		}
		self::schedule_backfill();
	}

	public static function uninstall(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), Runs::GROUP );
			as_unschedule_all_actions( self::BACKFILL_HOOK, array(), Runs::GROUP );
		}
		EndedSweep::uninstall();
	}

	public static function schedule_backfill(): void {
		if ( ! ERoom\ERoom::active() || false !== get_option( self::BACKFILL_OPTION, false ) ) {
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::BACKFILL_HOOK, null, Runs::GROUP ) ) {
			as_schedule_single_action( time(), self::BACKFILL_HOOK, array( 0 ), Runs::GROUP, true );
		}
	}

	public static function maybe_backfill(): void {
		self::schedule_backfill();
	}

	public static function plugin_activated( $plugin ): void {
		if ( is_string( $plugin ) && str_starts_with( $plugin, self::EROOM_PLUGIN_DIR ) ) {
			delete_option( self::BACKFILL_OPTION );
		}
	}

	public static function backfill( $after = 0 ): int {
		if ( ! ERoom\ERoom::active() ) {
			return 0;
		}
		global $wpdb;
		$after    = is_numeric( $after ) ? max( 0, (int) $after ) : 0;
		$ids      = array_map(
			'intval',
			Db::col(

					"SELECT p.ID FROM %i p LEFT JOIN %i s ON s.eroom_post_id = p.ID WHERE p.post_type IN (%s, %s) AND p.post_status = 'publish' AND p.ID > %d AND s.id IS NULL ORDER BY p.ID LIMIT %d /* outside-tx */",
					$wpdb->posts,
					Db::table( 'live_sessions' ),
					ERoom\ERoom::MEETING,
					ERoom\ERoom::WEBINAR,
					$after,
					self::BACKFILL_BATCH

			)
		);
		$linked   = 0;
		$deferred = LiveData::defer_units();
		try {
			foreach ( $ids as $post_id ) {
				try {
					Services::live_sessions()->link_eroom( $post_id, Actor::system() );
					++$linked;
				} catch ( \Throwable $e ) {
					SessionService::log( 'eRoom backfill skipped post ' . $post_id, $e );
				}
			}
		} finally {
			LiveData::resume_units( $deferred );
		}
		if ( count( $ids ) === self::BACKFILL_BATCH && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::BACKFILL_HOOK, array( (int) end( $ids ) ), Runs::GROUP, true );
		} elseif ( count( $ids ) < self::BACKFILL_BATCH ) {
			update_option( self::BACKFILL_OPTION, time(), true );
		}
		return $linked;
	}

	public function run( $after = 0 ): void {
		$done = $this->tick( is_numeric( $after ) ? max( 0, (int) $after ) : 0 );
		if ( $done['more'] && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), self::HOOK, array( $done['after'] ), Runs::GROUP, true );
		}
	}

	public function tick( int $after = 0, int $budget = self::BUDGET, ?\DateTimeImmutable $now = null ): array {
		$now      = $now ?? new \DateTimeImmutable( '@' . Clock::timestamp() );
		$deadline = microtime( true ) + max( 1, $budget );
		$out      = array(
			'sessions' => 0,
			'inserted' => 0,
			'more'     => false,
			'after'    => $after,
		);
		$deferred = LiveData::defer_units();
		try {
			return $this->tick_batches( $out, $deadline, $now );
		} finally {
			LiveData::resume_units( $deferred );
		}
	}

	private function tick_batches( array $out, float $deadline, \DateTimeImmutable $now ): array {
		while ( true ) {
			$ids = array_map(
				'intval',
				Db::col(

						"SELECT id FROM %i WHERE state = %d AND rrule <> '' AND starts_at IS NOT NULL AND ( ends_at IS NULL OR ends_at > %s ) AND id > %d ORDER BY id LIMIT %d /* outside-tx */",
						Db::table( 'live_sessions' ),
						SessionState::ACTIVE->value,
						SessionRepository::utc( $now ),
						$out['after'],
						self::BATCH

				)
			);
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline ) {
					$out['more'] = true;
					return $out;
				}
				$out['inserted'] += Services::live_sessions()->refresh_occurrences( $id, $now );
				++$out['sessions'];
				$out['after'] = $id;
				Services::reset();
			}
			if ( count( $ids ) < self::BATCH ) {
				return $out;
			}
		}
	}

	public static function before_delete( $post_id ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 ) {
			return;
		}
		$unit = Services::unit_repo()->id_for_post( $post_id );
		if ( $unit > 0 ) {
			self::$deleting[ $post_id ] = $unit;
		}
	}

	public static function deleted( $post_id ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		$unit_id = self::$deleting[ $post_id ] ?? 0;
		unset( self::$deleting[ $post_id ] );
		if ( $unit_id <= 0 ) {
			return;
		}
		$posts = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE object_type = %d AND object_id = %d', Db::table( 'object_posts' ), ObjectType::UNIT->value, $unit_id );
		$state = (int) Db::value( 'SELECT state FROM %i WHERE id = %d', Db::table( 'units' ), $unit_id );
		if ( 0 === $posts || ObjectState::TRASHED->value === $state ) {
			try {
				Services::live_sessions()->trash_for_unit( $unit_id );
			} catch ( \Throwable $e ) {
				SessionService::log( 'unit ' . $unit_id . ' sessions not trashed', $e );
			}
		}
	}
}
