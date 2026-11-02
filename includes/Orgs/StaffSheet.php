<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class StaffSheet {

	public function __construct(
		public readonly array $rows,
		public readonly int $examples_skipped,
		public readonly array $columns,
		public readonly bool $date1904,
		public readonly array $ignored = array(),
		public readonly string $mode = 'positional',
		public readonly array $mapping = array(),
		public readonly array $missing = array(),
		public readonly array $ambiguous = array()
	) {}

	public function needs_confirmation(): bool {
		return array() !== $this->missing && array() !== $this->ignored;
	}
}
