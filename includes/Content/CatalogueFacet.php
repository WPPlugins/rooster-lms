<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class CatalogueFacet {

	public function __construct(
		public readonly int $category_id,
		public readonly string $name,
		public readonly string $url,
		public readonly int $count,
		public readonly int $position,
		public readonly string $lang = ''
	) {}
}
