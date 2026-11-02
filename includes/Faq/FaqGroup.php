<?php

namespace RoosterLMS\Faq;

defined( 'ABSPATH' ) || exit;

final class FaqGroup {

	public const ACTIVE = 1;

	public const ARCHIVED = 3;

	public function __construct(
		public readonly int $id,
		public readonly int $parent_id,
		public readonly string $slug,
		public readonly string $name,
		public readonly int $position,
		public readonly int $state
	) {}

	public static function from_row( array $r ): self {
		return new self( (int) $r['id'], (int) $r['parent_id'], (string) $r['slug'], (string) $r['name'], (int) $r['position'], (int) $r['state'] );
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}
}
