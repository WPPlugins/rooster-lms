<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class Column {

	public function __construct(
		public readonly string $key,
		public readonly string $label,
		public readonly bool $sortable = false,
		public readonly string $align = 'start',
		public readonly bool $hideable = true,
		public readonly bool $visible = true,
		public readonly bool $data_column = false,
		public readonly bool $sr_only = false,
		public readonly string $html = '',
		public readonly string $width = '',
		public readonly string $priority = '',
		public readonly string $group = ''
	) {}
}
