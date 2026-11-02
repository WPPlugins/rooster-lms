<?php

namespace RoosterLMS\Privacy;

defined( 'ABSPATH' ) || exit;

final class PurgeResult {

	public function __construct( public readonly array $rows, public readonly bool $done ) {}

	public function total(): int {
		return array_sum( $this->rows );
	}
}
