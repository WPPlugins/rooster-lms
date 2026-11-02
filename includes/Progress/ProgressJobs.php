<?php

namespace RoosterLMS\Progress;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class ProgressJobs {

	public const SWEEP_HOOK = 'rooster_lms/sweep_runs';

	private const TIME_BUDGET = 20;

	private const SWEEP_INTERVAL = HOUR_IN_SECONDS;

	private const SWEEP_LIMIT = 500;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( ProgressService::JOB_HOOK, array( $this, 'run' ), 10, 1 );
		add_action( self::SWEEP_HOOK, array( self::class, 'sweep' ), 10, 0 );
	}

	public function run( $course_id ): void {
		$course_id = (int) $course_id;
		if ( $course_id <= 0 ) {
			return;
		}
		$deadline = microtime( true ) + self::TIME_BUDGET;
		$kind     = ProgressService::kind( $course_id );
		try {
			while ( true ) {
				$cursor = $this->claim( $kind );
				if ( null === $cursor ) {
					return;
				}
				$size = max( 1, (int) apply_filters( 'rooster_lms_recompute_batch_size', 200, $course_id ) );
				$next = Services::progress()->recompute_course_batch( $course_id, $cursor['status'], $cursor['after_id'], $size );
				Services::reset();
				if ( $this->store( $kind, $next, $course_id ) ) {
					return;
				}
				if ( microtime( true ) >= $deadline ) {
					ProgressService::enqueue( $course_id );
					return;
				}
			}
		} catch ( \Throwable $e ) {
			Services::reset();
			$this->fail( $kind, $course_id );
			throw $e;
		}
	}

	public static function sweep(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		global $wpdb;
		$kinds = Db::col( 'SELECT kind FROM %i WHERE kind LIKE %s AND status IN (1, 2) ORDER BY kind LIMIT %d', Db::table( 'runs' ), $wpdb->esc_like( 'recompute:' ) . '%', self::SWEEP_LIMIT );
		foreach ( $kinds as $kind ) {
			$course_id = (int) substr( (string) $kind, strlen( 'recompute:' ) );
			if ( $course_id > 0 ) {
				ProgressService::ensure_queued( $course_id );
			}
		}
	}

	public static function install(): void {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( false === has_action( 'action_scheduler_init', array( self::class, 'install' ) ) ) {
				add_action( 'action_scheduler_init', array( self::class, 'install' ) );
			}
			return;
		}
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::SWEEP_HOOK, array(), ProgressService::JOB_GROUP ) ) {
			as_schedule_recurring_action( time() + self::SWEEP_INTERVAL, self::SWEEP_INTERVAL, self::SWEEP_HOOK, array(), ProgressService::JOB_GROUP, true );
		}
		self::sweep();
	}

	private function fail( string $kind, int $course_id ): void {
		try {
			$fails = (int) Transaction::run(
				static function () use ( $kind ): int {
				$row = Db::row( 'SELECT id, status, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
					if ( null === $row || 3 === (int) $row['status'] ) {
						return 0;
					}
					$cursor          = ProgressService::cursor( (string) $row['cursor_json'] );
					$cursor['fails'] = $cursor['fails'] + 1;
					Db::query( 'UPDATE %i SET status = 1, cursor_json = %s WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $cursor ), (int) $row['id'] );
					return $cursor['fails'];
				}
			);
		} catch ( \Throwable $e ) {
			unset( $e );
			return;
		}
		if ( $fails <= 0 || ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => ProgressService::JOB_HOOK,
				'args'     => array( $course_id ),
				'group'    => ProgressService::JOB_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( array() === $pending ) {
			$delay = (int) min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** min( 6, $fails - 1 ) ) );
			as_schedule_single_action( time() + $delay, ProgressService::JOB_HOOK, array( $course_id ), ProgressService::JOB_GROUP, false );
		}
	}

	private function claim( string $kind ): ?array {
		return Transaction::run(
			static function () use ( $kind ): ?array {
			$row = Db::row( 'SELECT id, status, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
				if ( null === $row || 3 === (int) $row['status'] ) {
					return null;
				}
				$cursor = ProgressService::cursor( (string) $row['cursor_json'] );
				if ( $cursor['job_gen'] !== $cursor['gen'] ) {
					$cursor['status']   = 1;
					$cursor['after_id'] = 0;
					$cursor['job_gen']  = $cursor['gen'];
				}
				Db::query( 'UPDATE %i SET status = 2, started_at = COALESCE(started_at, %s), cursor_json = %s WHERE id = %d', Db::table( 'runs' ), Transaction::now(), wp_json_encode( $cursor ), (int) $row['id'] );
				return $cursor;
			}
		);
	}

	private function store( string $kind, ?array $next, int $course_id = 0 ): bool {
		return (bool) Transaction::run(
			static function () use ( $kind, $next, $course_id ): bool {
			$row = Db::row( 'SELECT id, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
				if ( null === $row ) {
					return true;
				}
				$cursor          = ProgressService::cursor( (string) $row['cursor_json'] );
				$cursor['fails'] = 0;
				if ( null === $next && $cursor['job_gen'] === $cursor['gen'] ) {
					Db::query( 'UPDATE %i SET status = 3, finished_at = %s, cursor_json = %s WHERE id = %d', Db::table( 'runs' ), Transaction::now(), wp_json_encode( $cursor ), (int) $row['id'] );
					if ( $course_id > 0 ) {
						Transaction::after_commit(
							static function () use ( $course_id ): void {
								do_action( 'rooster_lms_course_recomputed', $course_id );
							}
						);
					}
					return true;
				}
				if ( null === $next ) {
					$cursor['status']   = 1;
					$cursor['after_id'] = 0;
					$cursor['job_gen']  = $cursor['gen'];
				} else {
					$cursor['status']   = $next['status'];
					$cursor['after_id'] = $next['after_id'];
				}
				Db::query( 'UPDATE %i SET cursor_json = %s WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $cursor ), (int) $row['id'] );
				return false;
			}
		);
	}
}
