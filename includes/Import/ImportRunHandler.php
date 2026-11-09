<?php

namespace RoosterLMS\Import;

use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunErrors;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class ImportRunHandler implements RunHandler, RunErrors {

	private const LIMIT = 100;

	public function __construct( private readonly string $kind ) {}

	public function kind(): string {
		return $this->kind;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		$service = Services::imports();
		$source  = $service->source( $run->subject() );
		$steps   = $source->steps();
		if ( 'import_undo' === $this->kind ) {
			$target = Services::runs()->get( (int) ( $run->options['target_run'] ?? $run->parent_id ) );
			if ( null === $target ) {
				return null;
			}
			$ctx = $service->context( $target, $source->id(), false );
			$own = array(
				'undo_run'   => $run->id,
				'undo_actor' => $run->actor_id,
			);
			if ( ! empty( $run->options['force'] ) ) {
				$own['undo_force'] = true;
			}
			$ctx = new ImportContext( $ctx->run, $ctx->actor, array_merge( $ctx->options, $own ), $ctx->ledger, $ctx->findings, $ctx->dry_run );
			if ( ! isset( $cursor['step'] ) ) {
				foreach ( $steps as $guard ) {
					if ( $guard instanceof UndoGuard ) {
						$guard->before_undo( $ctx );
					}
				}
			}
			$index = (int) ( $cursor['step'] ?? count( $steps ) - 1 );
			if ( $index < 0 ) {
				Services::runs()->mark( $target->id, RunStatus::UNDONE );
				return null;
			}
			$step = $steps[ $index ] ?? null;
			$next = null === $step ? null : $step->undo( $ctx, (array) ( $cursor['cursor'] ?? array() ), $deadline );
			return null === $next
				? array(
					'step'   => $index - 1,
					'cursor' => array(),
				)
				: array(
					'step'   => $index,
					'cursor' => $next,
				);
		}
		$ctx   = $service->context( $run, $source->id(), $run->dry_run );
		$index = (int) ( $cursor['step'] ?? 0 );
		$step  = $steps[ $index ] ?? null;
		if ( null === $step ) {
			return null;
		}
		$phase = (string) ( $cursor['phase'] ?? 'batch' );
		if ( 'batch' === $phase ) {
			$next = $step->batch( $ctx, (string) ( $cursor['after'] ?? '' ), self::LIMIT, $deadline );
			return null === $next
				? array(
					'step'   => $index,
					'phase'  => 'finalise',
					'cursor' => array(),
				)
				: array(
					'step'  => $index,
					'phase' => 'batch',
					'after' => $next,
				);
		}
		$next = $step->finalise( $ctx, (array) ( $cursor['cursor'] ?? array() ), $deadline );
		return null === $next
			? array(
				'step'  => $index + 1,
				'phase' => 'batch',
				'after' => '',
			)
			: array(
				'step'   => $index,
				'phase'  => 'finalise',
				'cursor' => $next,
			);
	}

	public function errors( Run $run ): int {
		if ( 'import' !== $this->kind || $run->dry_run ) {
			return 0;
		}
		$n = 0;
		foreach ( $run->totals as $step ) {
			if ( is_array( $step ) && is_numeric( $step['failed'] ?? null ) ) {
				$n += max( 0, (int) $step['failed'] );
			}
		}
		return $n;
	}

	public function finish( Run $run, RunStatus $status ): void {
		$run_id = $run->id;
		$source = $run->subject();
		$state  = 'import_undo' === $this->kind && RunStatus::DONE === $status ? 'undone' : $status->slug();
		do_action( 'rooster_lms_import_finished', $run_id, $source, $state );
	}
}
