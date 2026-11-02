<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Audience {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly string $slug,
		public readonly string $name,
		public readonly int $position,
		public readonly array $job_role_ids,
		public readonly int $state = self::ACTIVE
	) {}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}
}
