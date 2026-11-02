<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class JobRole {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly string $slug,
		public readonly string $name,
		public readonly int $position,
		public readonly int $state
	) {}

	public static function from_row( array $row ): self {
		return new self( (int) $row['id'], (string) $row['slug'], (string) $row['name'], (int) $row['position'], (int) $row['state'] );
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}
}
