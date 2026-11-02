<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Outline {

	public function __construct(
		public readonly int $course_id,
		public readonly array $sections,
		public readonly array $items
	) {}

	public function items_in( ?int $section_id ): array {
		return array_values( array_filter( $this->items, static fn( Item $item ): bool => $item->section_id === $section_id ) );
	}

	public function first(): ?Item {
		return $this->items[0] ?? null;
	}

	public function next_after( int $item_id ): ?Item {
		foreach ( $this->items as $i => $item ) {
			if ( $item->id === $item_id ) {
				return $this->items[ $i + 1 ] ?? null;
			}
		}
		return null;
	}

	public function required_count(): int {
		return count( array_filter( $this->items, static fn( Item $item ): bool => $item->is_required ) );
	}

	public function has( int $item_id ): bool {
		foreach ( $this->items as $item ) {
			if ( $item->id === $item_id ) {
				return true;
			}
		}
		return false;
	}
}
