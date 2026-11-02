<?php

namespace RoosterLMS\Privacy;

use RoosterLMS\Domain\Services;
use RoosterLMS\Jobs\Run;
use RoosterLMS\Jobs\RunHandler;
use RoosterLMS\Jobs\RunStatus;

defined( 'ABSPATH' ) || exit;

final class UserCleanupHandler implements RunHandler {

	public function kind(): string {
		return 'user_cleanup';
	}

	public function batch( Run $run, array $cursor, float $deadline ): ?array {
		$result = Services::user_cleanup()->clean( max( 0.5, $deadline - microtime( true ) ), $run->actor() );
		$rows   = array_sum( $result['rows'] );
		Services::runs()->add_totals(
			$run->id,
			array(
				'users' => $result['users'],
				'rows'  => $rows,
			)
		);
		if ( $result['done'] || 0 === $rows ) {
			return null;
		}
		return array( 'passes' => (int) ( $cursor['passes'] ?? 0 ) + 1 );
	}

	public function finish( Run $run, RunStatus $status ): void {
		unset( $run, $status );
	}
}
