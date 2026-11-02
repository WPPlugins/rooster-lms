<?php

namespace RoosterLMS\Jobs;

defined( 'ABSPATH' ) || exit;

final class CallbackHandler implements RunHandler {

	public function __construct( private readonly string $kind, private readonly \Closure $batch, private readonly ?\Closure $finish = null ) {}

	public function kind(): string {
		return $this->kind;
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		return ( $this->batch )( $run, $cursor, $deadline );
	}

	public function finish( Run $run, RunStatus $status ): void {
		if ( null !== $this->finish ) {
			( $this->finish )( $run, $status );
		}
	}
}
