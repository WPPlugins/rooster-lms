<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class OrgUnit {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly int $parent_id,
		public readonly int $depth,
		public readonly int $position,
		public readonly string $name,
		public readonly string $address,
		public readonly ?int $seat_limit,
		public readonly int $state,
		public readonly int $type_id = 0
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['org_id'],
			(int) $row['parent_id'],
			(int) $row['depth'],
			(int) $row['position'],
			(string) $row['name'],
			(string) ( $row['address'] ?? '' ),
			null === ( $row['seat_limit'] ?? null ) ? null : (int) $row['seat_limit'],
			(int) $row['state'],
			(int) ( $row['type_id'] ?? 0 )
		);
	}

	public function is_root(): bool {
		return 0 === $this->depth;
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}

	public function to_location(): Location {
		return Location::from_unit( $this );
	}

	public function to_row(): array {
		return array(
			'id'         => $this->id,
			'org_id'     => $this->org_id,
			'parent_id'  => $this->parent_id,
			'depth'      => $this->depth,
			'position'   => $this->position,
			'name'       => $this->name,
			'address'    => $this->address,
			'seat_limit' => $this->seat_limit,
			'state'      => $this->state,
			'type_id'    => $this->type_id,
		);
	}
}
