<?php

namespace RoosterLMS\Jobs;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Import\ImportRunHandler;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class Runs {

	public const HOOK = 'rooster_lms/run';

	public const GROUP = 'rooster-lms';

	private const CLAIM_GRACE = 30;

	private const KIND_MAX = 32;

	private static array $deferred = array();

	private static array $held = array();

	private ?array $handlers = null;

	public function create( string $kind, array $options, Actor $actor, int $parent_id = 0 ): Run {
		$kind = substr( preg_replace( '/[^a-z0-9_:\-]/', '', strtolower( $kind ) ), 0, self::KIND_MAX );
		if ( '' === $kind ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$options['_actor_source'] = $actor->source->value;
		$dry                      = ! empty( $options['dry_run'] );
		$id                       = (int) Transaction::run(
			static function () use ( $kind, $options, $actor, $parent_id, $dry ): int {
			Db::query(

						"INSERT INTO %i (kind, status, dry_run, cursor_json, totals_json, options_json, actor_id, parent_id, control, updated_at) VALUES (%s, %d, %d, '{}', '{}', %s, %d, %d, 0, %s)",
						Db::table( 'runs' ),
						$kind,
						RunStatus::QUEUED->value,
						$dry ? 1 : 0,
						(string) wp_json_encode( $options ),
						$actor->user_id,
						max( 0, $parent_id ),
						Transaction::now()

				);
				return Db::insert_id();
			}
		);
		return $this->get( $id ) ?? DomainError::raise( ErrorCode::DB );
	}

	public function get( int $id ): ?Run {
		$row = $id > 0 ? Db::row( 'SELECT * FROM %i WHERE id = %d /* outside-tx */', Db::table( 'runs' ), $id ) : null;
		return null === $row ? null : Run::from_row( $row );
	}

	public function step( int $id, int $budget = 20 ): Run {
		$budget = max( 1, $budget );
		$run    = $this->get( $id );
		if ( null === $run ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$handler = $this->handlers()[ $run->handler_kind() ] ?? null;
		if ( null === $handler ) {
			DomainError::raise( ErrorCode::RUN_STATE, array( 'run_status' => $run->status->slug() ) );
		}
		$claimed = $this->claim( $id, $budget );
		if ( true !== $claimed ) {
			if ( RunStatus::CANCELLED === $claimed ) {
				$handler->finish( $this->get( $id ) ?? $run, RunStatus::CANCELLED );
			}
			return $this->get( $id ) ?? $run;
		}
		$deadline = microtime( true ) + $budget;
		$first    = true;
		while ( true ) {
			if ( ! $first && ! $this->renew( $id, $budget ) ) {
				break;
			}
			$first   = false;
			$control = RunControl::tryFrom( (int) Db::value( 'SELECT control FROM %i WHERE id = %d /* outside-tx */', Db::table( 'runs' ), $id ) ) ?? RunControl::NONE;
			if ( RunControl::NONE !== $control ) {
				$final = RunControl::CANCEL === $control ? RunStatus::CANCELLED : RunStatus::PAUSED;
				if ( $this->set_status( $id, $final ) && RunStatus::CANCELLED === $final ) {
					$handler->finish( $this->get( $id ) ?? $run, RunStatus::CANCELLED );
				}
				break;
			}
			$run = $this->get( $id ) ?? $run;
			OrgScope::forget();
			try {
				$next = $handler->batch( $run, $run->cursor, $deadline );
			} catch ( ClaimLost $e ) {
				unset( $e );
				Services::reset();
				unset( self::$held[ $id ] );
				break;
			} catch ( \Throwable $e ) {
				Services::reset();
				if ( $this->set_status( $id, RunStatus::FAILED ) ) {
					$handler->finish( $this->get( $id ) ?? $run, RunStatus::FAILED );
				}
				throw $e;
			}
			Services::reset();
			if ( null === $next ) {
				if ( $this->save_cursor( $id, $run->cursor ) ) {
					$fresh  = $this->get( $id ) ?? $run;
					$errors = $handler instanceof RunErrors ? $handler->errors( $fresh ) : 0;
					if ( $errors !== $fresh->errors() ) {
						try {
							$this->add_totals( $id, array( Run::ERRORS => $errors - $fresh->errors() ) );
						} catch ( ClaimLost $e ) {
							unset( $e, self::$held[ $id ] );
							break;
						}
					}
					$final = $errors > 0 ? RunStatus::FAILED : RunStatus::DONE;
					if ( $this->set_status( $id, $final ) ) {
						$handler->finish( $this->get( $id ) ?? $run, $final );
					}
				}
				break;
			}
			if ( ! $this->save_cursor( $id, $next ) ) {
				break;
			}
			if ( microtime( true ) >= $deadline ) {
				$this->release( $id );
				break;
			}
		}
		return $this->get( $id ) ?? $run;
	}

	public function run_until_done( int $id, int $budget = 20 ): Run {
		for ( $i = 0; $i < 1000000; $i++ ) {
			$run = $this->step( $id, $budget );
			if ( $run->status->is_final() || RunStatus::PAUSED === $run->status ) {
				return $run;
			}
			if ( null !== $run->locked_until && $run->locked_until > Clock::now() ) {
				usleep( 200000 );
			}
		}
		return $this->get( $id ) ?? DomainError::raise( ErrorCode::NOT_FOUND );
	}

	public function enqueue( int $id, bool $force = false ): void {
		if ( $id <= 0 ) {
			return;
		}
		if ( ! did_action( 'action_scheduler_init' ) ) {
			if ( array() === self::$deferred ) {
				add_action( 'action_scheduler_init', array( self::class, 'enqueue_deferred' ) );
			}
			self::$deferred[] = $id;
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$queued = $force ? self::has_pending( $id ) : as_has_scheduled_action( self::HOOK, array( $id ), self::GROUP );
		if ( ! $queued ) {
			as_enqueue_async_action( self::HOOK, array( $id ), self::GROUP, false );
		}
	}

	private static function has_pending( int $id ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return false;
		}
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'args'     => array( $id ),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		return is_array( $ids ) && array() !== $ids;
	}

	public static function enqueue_deferred(): void {
		$ids            = array_values( array_unique( self::$deferred ) );
		self::$deferred = array();
		foreach ( $ids as $id ) {
			Services::runs()->enqueue( (int) $id );
		}
	}

	public function control( int $id, RunControl $c, Actor $actor ): Run {
		$run = $this->get( $id );
		if ( null === $run ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::authorize( $run, $actor );
		$resume = (bool) Transaction::run(
			static function () use ( $id, $c ): bool {
			$row = Db::row( 'SELECT status FROM %i WHERE id = %d FOR UPDATE', Db::table( 'runs' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$status = RunStatus::tryFrom( (int) $row['status'] ) ?? RunStatus::FAILED;
				if ( $status->is_final() ) {
					DomainError::raise( ErrorCode::RUN_STATE, array( 'run_status' => $status->slug() ) );
				}
				if ( RunControl::NONE === $c && RunStatus::PAUSED === $status ) {
					Db::query( 'UPDATE %i SET control = 0, status = %d, updated_at = %s WHERE id = %d', Db::table( 'runs' ), RunStatus::QUEUED->value, Transaction::now(), $id );
					return true;
				}
				if ( RunControl::NONE !== $c && RunStatus::QUEUED === $status ) {
					if ( RunControl::CANCEL === $c ) {
						Db::query( 'UPDATE %i SET control = %d, status = %d, updated_at = %s, finished_at = %s WHERE id = %d', Db::table( 'runs' ), $c->value, RunStatus::CANCELLED->value, Transaction::now(), Transaction::now(), $id );
					} else {
						Db::query( 'UPDATE %i SET control = %d, status = %d, updated_at = %s WHERE id = %d', Db::table( 'runs' ), $c->value, RunStatus::PAUSED->value, Transaction::now(), $id );
					}
					return false;
				}
				Db::query( 'UPDATE %i SET control = %d, updated_at = %s WHERE id = %d', Db::table( 'runs' ), $c->value, Transaction::now(), $id );
				return false;
			}
		);
		if ( $resume ) {
			$this->enqueue( $id );
		}
		$fresh = $this->get( $id ) ?? $run;
		if ( RunStatus::CANCELLED === $fresh->status && ! $run->status->is_final() && RunStatus::QUEUED === $run->status ) {
			$handler = $this->handlers()[ $fresh->handler_kind() ] ?? null;
			if ( null !== $handler ) {
				$handler->finish( $fresh, RunStatus::CANCELLED );
			}
		}
		return $fresh;
	}

	public function add_totals( int $id, array $delta ): void {
		if ( array() === $delta ) {
			return;
		}
		Transaction::run(
			static function () use ( $id, $delta ): void {
			$row = Db::row( 'SELECT totals_json, locked_until FROM %i WHERE id = %d FOR UPDATE', Db::table( 'runs' ), $id );
				if ( isset( self::$held[ $id ] ) && (string) ( $row['locked_until'] ?? '' ) !== self::$held[ $id ] ) {
					throw new ClaimLost( 'The claim of the run was lost.' );
				}
				$json   = $row['totals_json'] ?? null;
				$totals = is_string( $json ) ? json_decode( $json, true ) : null;
				$totals = self::merge( is_array( $totals ) ? $totals : array(), $delta );
				Db::query( 'UPDATE %i SET totals_json = %s, updated_at = %s WHERE id = %d', Db::table( 'runs' ), (string) wp_json_encode( $totals ), Transaction::now(), $id );
			}
		);
	}

	public function set_options( int $id, array $options ): void {
		$run = $this->get( $id );
		if ( null === $run ) {
			return;
		}
		if ( isset( $run->options['_actor_source'] ) && ! isset( $options['_actor_source'] ) ) {
			$options['_actor_source'] = $run->options['_actor_source'];
		}
		Db::query( 'UPDATE %i SET options_json = %s, updated_at = %s WHERE id = %d', Db::table( 'runs' ), (string) wp_json_encode( $options ), Clock::now(), $id );
	}

	public function mark( int $id, RunStatus $status ): void {
		unset( self::$held[ $id ] );
		$this->set_status( $id, $status );
	}

	public function handlers(): array {
		if ( null !== $this->handlers ) {
			return $this->handlers;
		}
		$list = array_merge(
			array( Services::programme()->handler(), Services::staff_import()->handler() ),
			Services::bulk_enroller()->handlers(),
			array( new ImportRunHandler( 'import' ), new ImportRunHandler( 'import_undo' ) ),
			array(
				new \RoosterLMS\Assessment\RegradeRunHandler( 'regrade' ),
				new \RoosterLMS\Assessment\RegradeRunHandler( 'regrade_apply' ),
				new \RoosterLMS\Assessment\ReevaluateRunHandler( 'reeval' ),
				new \RoosterLMS\Assessment\ReevaluateRunHandler( 'reeval_apply' ),
				new \RoosterLMS\Assessment\SnapshotBackfillHandler(),
				new \RoosterLMS\Certificates\CertificateBackfillHandler(),
				new \RoosterLMS\Certificates\AttendanceCertificateHandler(),
				new \RoosterLMS\Privacy\UserCleanupHandler(),
				( new \RoosterLMS\Orgs\OrgDissolution() )->handler(),
				( new \RoosterLMS\Orgs\OrgDeletion() )->handler(),
				\RoosterLMS\Orgs\OfferingRoster::handler(),
				new \RoosterLMS\Assessment\ReleaseRunHandler( 'release' ),
				new \RoosterLMS\Assessment\ReleaseRunHandler( 'release_due' ),
				\RoosterLMS\Account\AnnouncementService::handler(),
				\RoosterLMS\Orgs\Registration\FieldPurge::handler(),
			)
		);
		$filtered       = apply_filters( 'rooster_lms_run_handlers', $list );
		$this->handlers = array();
		foreach ( is_array( $filtered ) ? $filtered : $list as $handler ) {
			if ( $handler instanceof RunHandler ) {
				$this->handlers[ $handler->kind() ] = $handler;
			}
		}
		return $this->handlers;
	}

	public function sweep(): void {
		$stale = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - 10 * MINUTE_IN_SECONDS );
		$rows  = Db::rows(

				'SELECT id, kind FROM %i WHERE status IN (%d, %d) AND ( locked_until IS NULL OR locked_until < %s ) AND updated_at < %s ORDER BY id LIMIT 200 /* outside-tx */',
				Db::table( 'runs' ),
				RunStatus::QUEUED->value,
				RunStatus::RUNNING->value,
				Clock::now(),
				$stale

		);
		$kinds = $this->handlers();
		foreach ( $rows as $row ) {
			if ( isset( $kinds[ (string) strtok( (string) $row['kind'], ':' ) ] ) ) {
				$this->enqueue( (int) $row['id'] );
			}
		}
	}

	private function claim( int $id, int $budget ): bool|RunStatus|null {
		unset( self::$held[ $id ] );
		return Transaction::run(
			static function () use ( $id, $budget ) {
			$row = Db::row( 'SELECT status, control, locked_until FROM %i WHERE id = %d FOR UPDATE', Db::table( 'runs' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$status  = RunStatus::tryFrom( (int) $row['status'] ) ?? RunStatus::FAILED;
				$control = RunControl::tryFrom( (int) $row['control'] ) ?? RunControl::NONE;
				$now     = Transaction::now();
				if ( $status->is_final() || ( null !== $row['locked_until'] && (string) $row['locked_until'] > $now ) ) {
					return null;
				}
				if ( RunControl::CANCEL === $control ) {
					Db::query( 'UPDATE %i SET status = %d, finished_at = %s, locked_until = NULL, updated_at = %s WHERE id = %d', Db::table( 'runs' ), RunStatus::CANCELLED->value, $now, $now, $id );
					return RunStatus::CANCELLED;
				}
				if ( RunControl::PAUSE === $control || RunStatus::PAUSED === $status ) {
					if ( RunStatus::PAUSED !== $status ) {
						Db::query( 'UPDATE %i SET status = %d, locked_until = NULL, updated_at = %s WHERE id = %d', Db::table( 'runs' ), RunStatus::PAUSED->value, $now, $id );
					}
					return null;
				}
				$until = gmdate( 'Y-m-d H:i:s', Clock::timestamp() + $budget + self::CLAIM_GRACE );
				Db::query( 'UPDATE %i SET status = %d, started_at = COALESCE(started_at, %s), locked_until = %s, updated_at = %s WHERE id = %d', Db::table( 'runs' ), RunStatus::RUNNING->value, $now, $until, $now, $id );
				self::$held[ $id ] = $until;
				return true;
			}
		);
	}

	private function renew( int $id, int $budget ): bool {
		$until = gmdate( 'Y-m-d H:i:s', Clock::timestamp() + $budget + self::CLAIM_GRACE );
		$ok    = $this->write_owned(
			$id,
			static function () use ( $id, $until ): void {
			Db::query( 'UPDATE %i SET locked_until = %s, updated_at = %s WHERE id = %d', Db::table( 'runs' ), $until, Clock::now(), $id );
			}
		);
		if ( $ok && isset( self::$held[ $id ] ) ) {
			self::$held[ $id ] = $until;
		}
		return $ok;
	}

	private function write_owned( int $id, callable $write ): bool {
		if ( ! isset( self::$held[ $id ] ) ) {
			$write();
			return true;
		}
		$token = self::$held[ $id ];
		$ok    = (bool) Transaction::run(
			static function () use ( $id, $token, $write ): bool {
			$current = Db::value( 'SELECT locked_until FROM %i WHERE id = %d FOR UPDATE', Db::table( 'runs' ), $id );
				if ( (string) $current !== $token ) {
					return false;
				}
				$write();
				return true;
			}
		);
		if ( ! $ok ) {
			unset( self::$held[ $id ] );
		}
		return $ok;
	}

	private function save_cursor( int $id, array $cursor ): bool {
		return $this->write_owned(
			$id,
			static function () use ( $id, $cursor ): void {
			Db::query( 'UPDATE %i SET cursor_json = %s, updated_at = %s WHERE id = %d', Db::table( 'runs' ), (string) wp_json_encode( (object) $cursor ), Clock::now(), $id );
			}
		);
	}

	private function release( int $id ): bool {
		$ok = $this->write_owned(
			$id,
			static function () use ( $id ): void {
			Db::query( 'UPDATE %i SET locked_until = NULL, updated_at = %s WHERE id = %d', Db::table( 'runs' ), Clock::now(), $id );
			}
		);
		unset( self::$held[ $id ] );
		return $ok;
	}

	private function set_status( int $id, RunStatus $status ): bool {
		$ok = $this->write_owned(
			$id,
			static function () use ( $id, $status ): void {
			$now = Clock::now();
				if ( $status->is_final() ) {
					Db::query( 'UPDATE %i SET status = %d, finished_at = %s, locked_until = NULL, updated_at = %s WHERE id = %d', Db::table( 'runs' ), $status->value, $now, $now, $id );
					return;
				}
				Db::query( 'UPDATE %i SET status = %d, locked_until = NULL, updated_at = %s WHERE id = %d', Db::table( 'runs' ), $status->value, $now, $id );
			}
		);
		unset( self::$held[ $id ] );
		return $ok;
	}

	private static function authorize( Run $run, Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		$import = in_array( $run->handler_kind(), array( 'import', 'import_undo' ), true );
		if ( $import ? Users::can( $actor->user_id, 'rooster_lms_import' ) : ( $actor->user_id > 0 && ( $actor->user_id === $run->actor_id || $actor->is_site_admin() ) ) ) {
			return;
		}
		DomainError::raise( ErrorCode::FORBIDDEN );
	}

	private static function merge( array $totals, array $delta ): array {
		foreach ( $delta as $key => $value ) {
			if ( is_array( $value ) ) {
				$totals[ $key ] = self::merge( is_array( $totals[ $key ] ?? null ) ? $totals[ $key ] : array(), $value );
			} elseif ( ( is_int( $value ) || is_float( $value ) ) && is_numeric( $totals[ $key ] ?? 0 ) ) {
				$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + $value;
			} else {
				$totals[ $key ] = $value;
			}
		}
		return $totals;
	}
}
