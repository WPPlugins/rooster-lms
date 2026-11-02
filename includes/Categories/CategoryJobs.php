<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressJobs;

defined( 'ABSPATH' ) || exit;

final class CategoryJobs {

	public const HOOK = 'rooster_lms/rebuild_categories';

	public const MIRROR_HOOK = 'rooster_lms/remirror_categories';

	public const GROUP = 'rooster-lms';

	private const TIME_BUDGET = 20;

	private const SWEEP_LIMIT = 100;

	private static bool $registered = false;

	private static array $deferred = array();

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( self::HOOK, array( $this, 'run_rebuild' ), 10, 1 );
		add_action( self::MIRROR_HOOK, array( $this, 'run_remirror' ), 10, 1 );
		add_action( ProgressJobs::SWEEP_HOOK, array( self::class, 'sweep' ), 10, 0 );
	}

	public function run_rebuild( $taxonomy ): void {
		$this->run( self::HOOK, $taxonomy );
	}

	public function run_remirror( $taxonomy ): void {
		$this->run( self::MIRROR_HOOK, $taxonomy );
	}

	public static function sweep(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		global $wpdb;
		$kinds = Db::col(

				'SELECT kind FROM %i WHERE ( kind LIKE %s OR kind LIKE %s ) AND status IN (1, 2) ORDER BY kind LIMIT %d',
				Db::table( 'runs' ),
				$wpdb->esc_like( 'categories:' ) . '%',
				$wpdb->esc_like( 'categories_mirror:' ) . '%',
				self::SWEEP_LIMIT

		);
		foreach ( $kinds as $kind ) {
			$kind = (string) $kind;
			$hook = str_starts_with( $kind, 'categories_mirror:' ) ? self::MIRROR_HOOK : self::HOOK;
			$tax  = CategoryTaxonomy::tryFrom( (int) substr( $kind, (int) strpos( $kind, ':' ) + 1 ) );
			if ( null !== $tax ) {
				self::ensure_queued( $hook, $tax );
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
		self::sweep();
	}

	public static function kind( string $hook, CategoryTaxonomy $taxonomy ): string {
		return ( self::MIRROR_HOOK === $hook ? 'categories_mirror:' : 'categories:' ) . $taxonomy->value;
	}

	public static function cursor( string $json ): array {
		$data = json_decode( $json, true );
		$data = is_array( $data ) ? $data : array();
		return array(
			'gen'     => max( 1, (int) ( $data['gen'] ?? 1 ) ),
			'job_gen' => max( 0, (int) ( $data['job_gen'] ?? 0 ) ),
			'phase'   => max( 1, (int) ( $data['phase'] ?? 1 ) ),
			'after'   => max( 0, (int) ( $data['after'] ?? 0 ) ),
			'fails'   => max( 0, (int) ( $data['fails'] ?? 0 ) ),
		);
	}

	public static function ensure_queued( string $hook, CategoryTaxonomy $taxonomy ): void {
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( array() === self::$deferred ) {
				add_action( 'action_scheduler_init', array( self::class, 'enqueue_deferred' ) );
			}
			self::$deferred[ $hook . '|' . $taxonomy->value ] = array( $hook, $taxonomy->value );
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( $hook, array( $taxonomy->value ), self::GROUP ) ) {
			self::enqueue( $hook, $taxonomy );
		}
	}

	public static function enqueue_deferred(): void {
		$deferred       = self::$deferred;
		self::$deferred = array();
		foreach ( $deferred as $entry ) {
			$tax = CategoryTaxonomy::tryFrom( $entry[1] );
			if ( null !== $tax ) {
				self::ensure_queued( $entry[0], $tax );
			}
		}
	}

	public static function deferred(): array {
		return array_values( self::$deferred );
	}

	private static function enqueue( string $hook, CategoryTaxonomy $taxonomy ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( $hook, array( $taxonomy->value ), self::GROUP, false );
		}
	}

	private function run( string $hook, $taxonomy ): void {
		$tax = CategoryTaxonomy::tryFrom( (int) $taxonomy );
		if ( null === $tax ) {
			return;
		}
		$kind     = self::kind( $hook, $tax );
		$deadline = microtime( true ) + self::TIME_BUDGET;
		try {
			while ( true ) {
				$cursor = $this->claim( $kind );
				if ( null === $cursor ) {
					return;
				}
				$size  = max( 1, (int) apply_filters( 'rooster_lms_category_rebuild_batch_size', 200, $tax->value ) );
				$state = array(
					'phase' => $cursor['phase'],
					'after' => $cursor['after'],
				);
				$next  = self::HOOK === $hook
					? Services::categories()->rebuild_batch( $tax, $state, $size )
					: Services::categories()->remirror_batch( $tax, $state, $size );
				Services::reset();
				if ( $this->store( $kind, $next ) ) {
					return;
				}
				if ( microtime( true ) >= $deadline ) {
					self::enqueue( $hook, $tax );
					return;
				}
			}
		} catch ( \Throwable $e ) {
			Services::reset();
			$this->fail( $kind, $hook, $tax );
			throw $e;
		}
	}

	private function claim( string $kind ): ?array {
		return Transaction::run(
			static function () use ( $kind ): ?array {
			$row = Db::row( 'SELECT id, status, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
				if ( null === $row || 3 === (int) $row['status'] ) {
					return null;
				}
				$cursor = self::cursor( (string) $row['cursor_json'] );
				if ( $cursor['job_gen'] !== $cursor['gen'] ) {
					$cursor['phase']   = 1;
					$cursor['after']   = 0;
					$cursor['job_gen'] = $cursor['gen'];
				}
				Db::query( 'UPDATE %i SET status = 2, started_at = COALESCE(started_at, %s), cursor_json = %s WHERE id = %d', Db::table( 'runs' ), Transaction::now(), wp_json_encode( $cursor ), (int) $row['id'] );
				return $cursor;
			}
		);
	}

	private function store( string $kind, ?array $next ): bool {
		return (bool) Transaction::run(
			static function () use ( $kind, $next ): bool {
			$row = Db::row( 'SELECT id, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
				if ( null === $row ) {
					return true;
				}
				$cursor          = self::cursor( (string) $row['cursor_json'] );
				$cursor['fails'] = 0;
				if ( null === $next && $cursor['job_gen'] === $cursor['gen'] ) {
					Db::query( 'UPDATE %i SET status = 3, finished_at = %s, cursor_json = %s WHERE id = %d', Db::table( 'runs' ), Transaction::now(), wp_json_encode( $cursor ), (int) $row['id'] );
					return true;
				}
				if ( null === $next ) {
					$cursor['phase']   = 1;
					$cursor['after']   = 0;
					$cursor['job_gen'] = $cursor['gen'];
				} else {
					$cursor['phase'] = (int) $next['phase'];
					$cursor['after'] = (int) $next['after'];
				}
				Db::query( 'UPDATE %i SET cursor_json = %s WHERE id = %d', Db::table( 'runs' ), wp_json_encode( $cursor ), (int) $row['id'] );
				return false;
			}
		);
	}

	private function fail( string $kind, string $hook, CategoryTaxonomy $tax ): void {
		try {
			$fails = (int) Transaction::run(
				static function () use ( $kind ): int {
				$row = Db::row( 'SELECT id, status, cursor_json FROM %i WHERE kind = %s ORDER BY id DESC LIMIT 1 FOR UPDATE', Db::table( 'runs' ), $kind );
					if ( null === $row || 3 === (int) $row['status'] ) {
						return 0;
					}
					$cursor          = self::cursor( (string) $row['cursor_json'] );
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
				'hook'     => $hook,
				'args'     => array( $tax->value ),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( array() === $pending ) {
			$delay = (int) min( HOUR_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** min( 6, $fails - 1 ) ) );
			as_schedule_single_action( time() + $delay, $hook, array( $tax->value ), self::GROUP, false );
		}
	}
}
