<?php

namespace RoosterLMS\Activities;

defined( 'ABSPATH' ) || exit;

final class Recorded {

	public function __construct(
		public readonly bool $recorded,
		public readonly bool $duplicate,
		public readonly bool $completed,
		public readonly ?float $score_percent,
		public readonly int $attempt_no
	) {}
}
