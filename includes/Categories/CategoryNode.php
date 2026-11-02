<?php

namespace RoosterLMS\Categories;

defined( 'ABSPATH' ) || exit;

final class CategoryNode {

	public function __construct(
		public readonly Category $category,
		public readonly int $term_id,
		public readonly string $lang,
		public readonly string $name,
		public readonly string $slug,
		public readonly string $description,
		public readonly string $url
	) {}
}
