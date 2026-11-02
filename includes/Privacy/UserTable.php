<?php

namespace RoosterLMS\Privacy;

defined( 'ABSPATH' ) || exit;

final class UserTable {

	public function __construct(
		public readonly string $table,
		public readonly string $column,
		public readonly string $group_id,
		public readonly string $group_label,
		public readonly array $export_columns,
		public readonly string $order_by,
		public readonly array $children = array(),
		public readonly bool $keep_row_for_live_user = false
	) {}
}
