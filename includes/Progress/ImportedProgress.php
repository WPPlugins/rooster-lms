<?php

namespace RoosterLMS\Progress;

defined( 'ABSPATH' ) || exit;

final class ImportedProgress {

	public function __construct(
		public readonly ProgressStatus $status,
		public readonly int $percent,
		public readonly ?string $started_at,
		public readonly ?string $completed_at,
		public readonly array $items,
		public readonly int $flags,
		public readonly array $started = array()
	) {}
}
