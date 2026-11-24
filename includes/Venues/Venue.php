<?php

namespace RoosterLMS\Venues;

defined( 'ABSPATH' ) || exit;

final class Venue {

	public const ACTIVE = 1;

	public const ARCHIVED = 2;

	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $address,
		public readonly string $city,
		public readonly string $country,
		public readonly string $map_url,
		public readonly int $capacity,
		public readonly string $timezone,
		public readonly int $org_location_id,
		public readonly int $state,
		public readonly int $store_id = 0
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(string) $r['name'],
			(string) $r['address'],
			(string) $r['city'],
			(string) $r['country'],
			(string) $r['map_url'],
			(int) $r['capacity'],
			(string) $r['timezone'],
			(int) ( $r['org_location_id'] ?? 0 ),
			(int) $r['state'],
			(int) ( $r['store_id'] ?? 0 )
		);
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->state;
	}
}
