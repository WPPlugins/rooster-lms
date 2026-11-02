<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class LocationService {

	public function create( int $org_id, string $name, Actor $actor, string $address = '' ): Location {
		Authorize::org_write( $actor, $org_id );
		$root = Services::org_unit_repo()->root( $org_id );
		if ( null === $root ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$root_id = $root->id;
		return Location::from_unit( self::write( static fn(): OrgUnit => Services::org_units()->create( $org_id, $root_id, $name, $actor, $address ) ) );
	}

	public function rename( int $id, string $name, Actor $actor, ?string $address = null ): Location {
		return Location::from_unit( self::write( static fn(): OrgUnit => Services::org_units()->rename( $id, $name, $actor, $address ) ) );
	}

	public function reorder( int $org_id, array $ids, Actor $actor ): void {
		Authorize::org_write( $actor, $org_id );
		$root = Services::org_unit_repo()->root( $org_id );
		if ( null === $root ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$root_id = $root->id;
		self::write( static fn() => Services::org_units()->reorder( $root_id, $ids, $actor ) );
	}

	public function archive( int $id, Actor $actor ): int {
		return (int) self::write( static fn(): int => Services::org_units()->archive( $id, $actor ) );
	}

	private static function write( callable $work ): mixed {
		return Transaction::in_transaction() ? OrgUnitService::within_outer( $work ) : $work();
	}
}
