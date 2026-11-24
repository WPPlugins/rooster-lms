<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class CatalogueQuery {

	public function __construct(
		public readonly int $page = 1,
		public readonly int $per_page = 12,
		public readonly string $orderby = 'newest',
		public readonly bool $enrolled_only = false,
		public readonly string $lang = '',
		public readonly int $category_id = 0,
		public readonly bool $include_subtree = true,
		public readonly bool $with_facets = false,
		public readonly string $search = '',
		public readonly string|array $delivery = '',
		public readonly string|array $month = '',
		public readonly string|array $city = '',
		public readonly int $level_id = 0,
		public readonly bool $saved_only = false,
		public readonly bool $with_levels = false,
		public readonly array $category_ids = array(),
		public readonly array $level_ids = array(),
		public readonly string $availability = '',
		public readonly array $facet_ids = array(),
		public readonly bool $with_availability = false,
		public readonly array $prices = array(),
		public readonly int $rating = 0,
		public readonly array $instructors = array(),
		public readonly array $badges = array(),
		public readonly array $count = array(),
		public readonly array $languages = array(),
		public readonly array $lengths = array(),
		public readonly array $course_ids = array()
	) {}

	public function deliveries(): array {
		return array_values( array_unique( array_filter( self::strings( $this->delivery ), static fn( string $slug ): bool => null !== Delivery::from_slug( $slug ) ) ) );
	}

	public function months(): array {
		return array_values( array_unique( array_filter( self::strings( $this->month ), static fn( string $m ): bool => 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $m ) ) ) );
	}

	public function cities(): array {
		return array_values( array_unique( array_filter( array_map( static fn( string $c ): string => mb_substr( trim( $c ), 0, 100 ), self::strings( $this->city ) ), static fn( string $c ): bool => '' !== $c ) ) );
	}

	private static function strings( string|array $value ): array {
		return array_values( array_filter( array_map( 'strval', array_filter( (array) $value, 'is_scalar' ) ), static fn( string $v ): bool => '' !== $v ) );
	}
}
