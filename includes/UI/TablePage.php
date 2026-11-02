<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class TablePage {

	public function __construct(
		public readonly array $rows,
		public readonly ?int $total,
		public readonly bool $more = false,
		public readonly string $after = '',
		public readonly array $counts = array()
	) {}
}
