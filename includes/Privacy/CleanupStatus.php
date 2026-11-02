<?php

namespace RoosterLMS\Privacy;

defined( 'ABSPATH' ) || exit;

final class CleanupStatus {

	public function __construct( public readonly array $orphans, public readonly int $users, public readonly ?array $last_run ) {}

	public function total(): int {
		return array_sum( $this->orphans );
	}
}
