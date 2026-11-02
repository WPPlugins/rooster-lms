<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class AccessTemplate {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly ?int $source_id,
		public readonly string $name,
		public readonly string $updated_at,
		public readonly int $state = self::ACTIVE
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['org_id'],
			null === $row['source_id'] ? null : (int) $row['source_id'],
			(string) $row['name'],
			(string) $row['updated_at'],
			(int) ( $row['state'] ?? self::ACTIVE )
		);
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}

	public function is_master(): bool {
		return 0 === $this->org_id;
	}
}
