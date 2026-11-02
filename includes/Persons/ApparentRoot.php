<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class ApparentRoot {

	private static array $boundaries = array();

	private static array $unit_orgs = array();

	public static function node(): ?array {
		if ( ! function_exists( 'rooster_lms_apparent_root' ) ) {
			return null;
		}
		$node = rooster_lms_apparent_root();
		if ( ! is_array( $node ) || ! in_array( $node['kind'] ?? '', array( 'org', 'unit' ), true ) || (int) ( $node['id'] ?? 0 ) <= 0 ) {
			return null;
		}
		if ( class_exists( \RoosterLMS\Orgs\ApparentRoot::class ) && ! \RoosterLMS\Orgs\ApparentRoot::hides() ) {
			return null;
		}
		return array(
			'kind'   => (string) $node['kind'],
			'id'     => (int) $node['id'],
			'org_id' => (int) ( $node['org_id'] ?? ( 'org' === $node['kind'] ? $node['id'] : 0 ) ),
		);
	}

	public static function key(): string {
		$node = self::node();
		return null === $node ? '' : $node['kind'] . ':' . $node['id'];
	}

	public static function above( PersonTarget $type, int $id ): bool {
		if ( null === self::node() ) {
			return false;
		}
		$boundary = self::boundary();
		switch ( $type ) {
			case PersonTarget::ORG:
				return isset( $boundary['orgs'][ $id ] ) || $boundary['root_org'] === $id;
			case PersonTarget::ORG_UNIT:
				if ( isset( $boundary['units'][ $id ] ) ) {
					return true;
				}
				self::unit_orgs( array( $id ) );
				return isset( $boundary['orgs'][ self::$unit_orgs[ $id ] ?? 0 ] );
			case PersonTarget::COMMITTEE:
				$group = Services::person_repo()->group( $id );
				if ( null === $group || null === $group->owner() ) {
					return false;
				}
				return self::above( $group->owner(), $group->owner_id );
			default:
				return false;
		}
	}

	public static function visible( array $links ): array {
		if ( null === self::node() ) {
			return $links;
		}
		$committees = array();
		foreach ( $links as $link ) {
			if ( PersonTarget::COMMITTEE === $link->target_type ) {
				$committees[] = $link->target_id;
			}
		}
		$units = array();
		foreach ( Services::person_repo()->groups( $committees ) as $group ) {
			if ( PersonTarget::ORG_UNIT->value === $group->owner_type ) {
				$units[] = $group->owner_id;
			}
		}
		foreach ( $links as $link ) {
			if ( PersonTarget::ORG_UNIT === $link->target_type ) {
				$units[] = $link->target_id;
			}
		}
		self::unit_orgs( $units );
		return array_values( array_filter( $links, static fn( PersonLink $link ): bool => ! self::above( $link->target_type, $link->target_id ) ) );
	}

	public static function forget(): void {
		if ( class_exists( \RoosterLMS\Orgs\ApparentRoot::class ) ) {
			\RoosterLMS\Orgs\ApparentRoot::forget();
		}
		self::$boundaries = array();
		self::$unit_orgs  = array();
	}

	private static function boundary(): array {
		$node = self::node();
		$memo = null === $node ? '' : $node['kind'] . ':' . $node['id'];
		if ( isset( self::$boundaries[ $memo ] ) ) {
			return self::$boundaries[ $memo ];
		}
		$unit                      = null !== $node && 'unit' === $node['kind'] && $node['org_id'] > 0;
		self::$boundaries[ $memo ] = array(
			'orgs'     => null === $node ? array() : array_fill_keys( \RoosterLMS\Orgs\ApparentRoot::orgs_above(), true ),
			'units'    => $unit ? array_fill_keys( \RoosterLMS\Orgs\ApparentRoot::units_above( $node['org_id'] ), true ) : array(),
			'root_org' => $unit ? $node['org_id'] : 0,
		);
		return self::$boundaries[ $memo ];
	}

	private static function unit_orgs( array $unit_ids ): void {
		$miss = array_values( array_filter( PersonRepository::ids( $unit_ids ), static fn( int $id ): bool => ! isset( self::$unit_orgs[ $id ] ) ) );
		if ( array() === $miss ) {
			return;
		}
		global $wpdb;
		foreach ( $miss as $id ) {
			self::$unit_orgs[ $id ] = 0;
		}
		foreach ( Db::rows( SqlPart::of( 'SELECT id, org_id FROM %i WHERE 1 = 1', Db::table( 'org_units' ) )->add( SqlPart::and_in( 'id', $miss ) ) ) as $row ) {
			self::$unit_orgs[ (int) $row['id'] ] = (int) $row['org_id'];
		}
	}
}
