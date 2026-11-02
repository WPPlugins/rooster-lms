<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class StaffPreview {

	public function __construct(
		public readonly array $rows,
		public readonly array $totals,
		public readonly string $hash,
		public readonly array $columns = array(),
		public readonly string $mode = 'positional',
		public readonly array $mapping = array(),
		public readonly array $missing = array(),
		public readonly bool $confirm = false
	) {}
}
