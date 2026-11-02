<?php

namespace RoosterLMS\Privacy;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;

defined( 'ABSPATH' ) || exit;

final class UserCleanup {

	public const SWEEP_HOOK = 'rooster_lms/user_cleanup';

	public const REMOVED_HOOK = 'rooster_lms/purge_removed_user';

	public const GROUP = 'rooster-lms';

	public const LAST_OPTION = 'rooster_lms_user_cleanup_last';

	public const PASS = 200;

	public const INLINE_SECONDS = 2.0;

	public const SWEEP_SECONDS = 20.0;

	public const REMOVED_DELAY = 60;

	public const CAP = 1000;

	private static bool $registered = false;

	private static bool $in_sweep = false;

	private static ?bool $multisite = null;

	public static function force_multisite( ?bool $multisite ): void {
		self::$multisite = $multisite;
	}

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'deleted_user', array( $this, 'on_deleted_user' ), 20, 1 );
		add_action( 'remove_user_from_blog', array( $this, 'on_removed_from_blog' ), 20, 2 );
		add_action( 'add_user_to_blog', array( $this, 'on_added_to_blog' ), 20, 3 );
		add_action( self::SWEEP_HOOK, array( $this, 'sweep' ), 10, 0 );
		add_action( self::REMOVED_HOOK, array( $this, 'purge_removed' ), 10, 1 );
	}

	public function on_deleted_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		if ( ( self::$multisite ?? is_multisite() ) && self::account_exists( $user_id ) ) {
			return;
		}
		$result = Services::user_data()->purge_user( $user_id, 'deleted', microtime( true ) + self::INLINE_SECONDS );
		self::log( 'deleted', array( $user_id ), $result->total() );
		if ( ! $result->done ) {
			self::schedule_sweep();
		}
	}

	public function on_removed_from_blog( $user_id, $blog_id = 0 ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || get_current_blog_id() !== (int) $blog_id ) {
			return;
		}
		self::when_scheduler_ready(
			static function () use ( $user_id ): void {
				if ( function_exists( 'as_schedule_single_action' ) ) {
					as_schedule_single_action( Clock::timestamp() + self::REMOVED_DELAY, self::REMOVED_HOOK, array( $user_id ), self::GROUP, false );
				}
			}
		);
	}

	public function on_added_to_blog( $user_id, $role = '', $blog_id = 0 ): void {
		unset( $role );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || get_current_blog_id() !== (int) $blog_id ) {
			return;
		}
		self::when_scheduler_ready(
			static function () use ( $user_id ): void {
				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( self::REMOVED_HOOK, array( $user_id ), self::GROUP );
				}
			}
		);
	}

	public function purge_removed( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$exists = self::account_exists( $user_id );
		if ( $exists && is_user_member_of_blog( $user_id ) ) {
			return;
		}
		$result = Services::user_data()->purge_user( $user_id, $exists ? 'removed' : 'deleted', microtime( true ) + self::SWEEP_SECONDS );
		self::log( $exists ? 'removed' : 'deleted', array( $user_id ), $result->total() );
		if ( ! $result->done ) {
			$this->on_removed_from_blog( $user_id, get_current_blog_id() );
		}
	}

	private static function account_exists( int $user_id ): bool {
		global $wpdb;
		return null !== Db::value( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->users, $user_id );
	}

	public function status(): CleanupStatus {
		global $wpdb;
		$orphans = array();
		foreach ( Services::user_data()->tables() as $t ) {
			$orphans[ $t->table ] = (int) Db::value(

					'SELECT COUNT(*) FROM ( SELECT 1 FROM %i t LEFT JOIN %i u ON u.ID = t.%i WHERE t.%i > 0 AND u.ID IS NULL LIMIT %d ) x',
					\RoosterLMS\Core\Schema::table( $t->table ),
					$wpdb->users,
					$t->column,
					$t->column,
					self::CAP

			);
		}
		$last = get_option( self::LAST_OPTION, null );
		return new CleanupStatus( $orphans, count( $this->orphan_ids( 0, self::CAP ) ), is_array( $last ) ? $last : null );
	}

	public function clean( float $budget_s, Actor $actor ): array {
		if ( ! $actor->is_trusted() && ( $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'rooster_lms_manage_settings' ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$deadline = microtime( true ) + max( 0.1, $budget_s );
		$users    = array();
		$rows     = array();
		$done     = false;
		while ( microtime( true ) < $deadline ) {
			$ids = $this->orphan_ids( 0, self::PASS );
			if ( array() === $ids ) {
				$done = true;
				break;
			}
			$removed = 0;
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				$result = Services::user_data()->purge_user( $id, 'deleted', $deadline );
				foreach ( $result->rows as $table => $n ) {
					$rows[ $table ] = ( $rows[ $table ] ?? 0 ) + $n;
				}
				if ( $result->total() > 0 ) {
					$users[ $id ] = true;
					$removed     += $result->total();
				}
			}
			if ( 0 === $removed ) {
				break;
			}
		}
		if ( ! $done ) {
			$done = array() === $this->orphan_ids( 0, 1 );
		}
		$summary = array(
			'at'    => Clock::now(),
			'users' => count( $users ),
			'rows'  => array_sum( $rows ),
			'done'  => $done,
		);
		update_option( self::LAST_OPTION, $summary, false );
		self::log( 'clean', array_keys( $users ), $summary['rows'] );
		if ( ! $done && $summary['rows'] > 0 && ! self::$in_sweep ) {
			self::schedule_sweep();
		}
		return array(
			'users' => count( $users ),
			'rows'  => $rows,
			'done'  => $done,
		);
	}

	public function orphan_ids( int $after = 0, int $limit = 200 ): array {
		global $wpdb;
		$limit = max( 1, $limit );
		$ids   = array();
		foreach ( Services::user_data()->tables() as $t ) {
			$found = Db::col(

					'SELECT DISTINCT t.%i FROM %i t LEFT JOIN %i u ON u.ID = t.%i WHERE t.%i > %d AND u.ID IS NULL ORDER BY t.%i LIMIT %d',
					$t->column,
					\RoosterLMS\Core\Schema::table( $t->table ),
					$wpdb->users,
					$t->column,
					$t->column,
					max( 0, $after ),
					$t->column,
					$limit

			);
			foreach ( $found as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		$ids = array_keys( $ids );
		sort( $ids );
		return array_values( array_slice( array_filter( $ids, static fn( int $id ): bool => $id > 0 ), 0, $limit ) );
	}

	public function sweep(): void {
		self::$in_sweep = true;
		try {
			$result = $this->clean( self::SWEEP_SECONDS, Actor::job() );
		} finally {
			self::$in_sweep = false;
		}
		if ( ! $result['done'] && array_sum( $result['rows'] ) > 0 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( Clock::timestamp() + 1, self::SWEEP_HOOK, array(), self::GROUP, false );
		}
	}

	public static function schedule_sweep(): void {
		self::when_scheduler_ready(
			static function (): void {
				if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SWEEP_HOOK, array(), self::GROUP ) ) {
					as_enqueue_async_action( self::SWEEP_HOOK, array(), self::GROUP, true );
				}
			}
		);
	}

	private static function when_scheduler_ready( callable $callback ): void {
		if ( did_action( 'action_scheduler_init' ) ) {
			$callback();
			return;
		}
		add_action( 'action_scheduler_init', $callback );
	}

	private static function log( string $what, array $user_ids, int $rows ): void {
		if ( $rows <= 0 ) {
			return;
		}
		Db::query(

				'INSERT INTO %i (logged_at, level, channel, actor_id, message, context) VALUES (%s, %d, %s, %d, %s, %s)',
				\RoosterLMS\Core\Schema::table( 'log' ),
				Clock::now(),
				1,
				'privacy',
				get_current_user_id(),
				'user_cleanup:' . $what,
				(string) wp_json_encode(
					array(
						'user_ids' => array_slice( array_map( 'intval', $user_ids ), 0, 200 ),
						'rows'     => $rows,
					)
				)

		);
	}
}
