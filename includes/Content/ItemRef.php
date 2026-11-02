<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class ItemRef {

	public function __construct(
		public readonly int $item_id,
		public readonly int $unit_id,
		public readonly int $post_id
	) {}
}
