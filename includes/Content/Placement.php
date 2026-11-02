<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Placement {

	public function __construct(
		public readonly Item $item,
		public readonly ObjectState $unit_state,
		public readonly int $unit_home_post_id
	) {}
}
