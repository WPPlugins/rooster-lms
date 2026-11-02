<?php

namespace RoosterLMS\CourseInfo;

defined( 'ABSPATH' ) || exit;

final class Lookup {

	public const ACTIVE = 1;

	public const ARCHIVED = 3;

	public function __construct(
		public readonly int $id,
		public readonly string $slug,
		public readonly string $label,
		public readonly int $position,
		public readonly int $state,
		public readonly bool $builtin,
		public readonly string $color = '',
		public readonly string $icon = ''
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(string) $r['slug'],
			(string) $r['label'],
			(int) $r['position'],
			(int) $r['state'],
			1 === (int) $r['builtin'],
			(string) ( $r['color'] ?? '' ),
			(string) ( $r['icon'] ?? '' )
		);
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}
}
