<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class PathSummary {

	public function __construct(
		public readonly ?PathNode $first,
		public readonly int $more,
		public readonly bool $hidden_only,
		public readonly bool $cycle
	) {}
}
