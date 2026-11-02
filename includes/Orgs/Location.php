<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Location {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly string $name,
		public readonly int $position,
		public readonly int $state,
		public readonly string $address = ''
	) {}

	public static function from_row( array $row ): self {
		return new self( (int) $row['id'], (int) $row['org_id'], (string) $row['name'], (int) $row['position'], (int) $row['state'], (string) ( $row['address'] ?? '' ) );
	}

	public static function from_unit( OrgUnit $unit ): self {
		return new self( $unit->id, $unit->org_id, $unit->name, $unit->position, $unit->state, $unit->address );
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}
}
