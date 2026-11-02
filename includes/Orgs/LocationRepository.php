<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class LocationRepository {

	public function for_org( int $org_id, bool $archived = false ): array {
		$root = Services::org_unit_repo()->root( $org_id );
		if ( null === $root ) {
			return array();
		}
		return array_map( static fn( OrgUnit $u ): Location => Location::from_unit( $u ), Services::org_unit_repo()->children( $root->id, $archived ) );
	}

	public function get( int $id ): ?Location {
		return $this->get_many( array( $id ) )[ $id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$out = array();
		foreach ( Services::org_unit_repo()->get_many( $ids ) as $id => $unit ) {
			if ( ! $unit->is_root() ) {
				$out[ $id ] = Location::from_unit( $unit );
			}
		}
		return $out;
	}

	public function names( array $ids, string $lang = '' ): array {
		$ids = array_keys( $this->get_many( $ids ) );
		return array() === $ids ? array() : Services::org_unit_repo()->names( $ids, $lang );
	}

	public function forget(): void {
		Services::org_unit_repo()->forget();
	}
}
