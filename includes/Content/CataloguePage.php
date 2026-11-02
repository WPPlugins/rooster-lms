<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class CataloguePage {

	public function __construct(
		public readonly array $rows,
		public readonly int $total,
		public readonly int $pages,
		public readonly array $facets = array(),
		public readonly ?\RoosterLMS\Categories\Category $category = null,
		public readonly string $order = 'newest',
		public readonly array $levels = array(),
		public readonly array $availability = array(),
		public readonly array $groups = array()
	) {}
}
