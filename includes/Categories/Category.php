<?php

namespace RoosterLMS\Categories;

defined( 'ABSPATH' ) || exit;

final class Category {

	public function __construct(
		public readonly int $id,
		public readonly CategoryTaxonomy $taxonomy,
		public readonly int $parent_id,
		public readonly int $position,
		public readonly int $depth,
		public readonly int $tree_rank,
		public readonly ?int $image_id,
		public readonly string $icon,
		public readonly string $color,
		public readonly int $direct_count,
		public readonly int $subtree_count,
		public readonly CourseOrder $course_order,
		public readonly CategoryState $state
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			CategoryTaxonomy::tryFrom( (int) $row['taxonomy'] ) ?? CategoryTaxonomy::COURSE,
			(int) $row['parent_id'],
			(int) $row['position'],
			(int) $row['depth'],
			(int) ( $row['tree_rank'] ?? 0 ),
			null === $row['image_id'] || (int) $row['image_id'] <= 0 ? null : (int) $row['image_id'],
			(string) $row['icon'],
			(string) $row['color'],
			(int) $row['direct_count'],
			(int) $row['subtree_count'],
			CourseOrder::tryFrom( (int) $row['course_order'] ) ?? CourseOrder::MANUAL,
			CategoryState::tryFrom( (int) $row['state'] ) ?? CategoryState::DELETED
		);
	}

	public function is_active(): bool {
		return CategoryState::ACTIVE === $this->state;
	}
}
