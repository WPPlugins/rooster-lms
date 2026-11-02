<?php

namespace RoosterLMS\Jobs;

use RoosterLMS\Domain\Services;
use RoosterLMS\Progress\ProgressJobs;

defined( 'ABSPATH' ) || exit;

final class RunJobs {

	private const BUDGET = 20;

	private static bool $registered = false;

	public function __construct( private readonly int $budget = self::BUDGET ) {}

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( Runs::HOOK, array( $this, 'run' ), 10, 1 );
		add_action( ProgressJobs::SWEEP_HOOK, array( $this, 'sweep' ), 20, 0 );
	}

	public function run( $run_id ): void {
		$run_id = (int) $run_id;
		if ( $run_id <= 0 ) {
			return;
		}
		$run = Services::runs()->step( $run_id, max( 1, $this->budget ) );
		if ( ( RunStatus::RUNNING === $run->status || RunStatus::QUEUED === $run->status ) && null === $run->locked_until ) {
			Services::runs()->enqueue( $run_id, true );
		}
	}

	public function sweep(): void {
		Services::runs()->sweep();
	}
}
