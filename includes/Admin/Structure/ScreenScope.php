<?php

namespace RoosterLMS\Admin\Structure;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class ScreenScope {

	public static function org_ids( int $mask = OrgScope::MANAGE_MASK ): ?array {
		return self::site_wide() ? ApparentRoot::branch_org_ids() : self::scope()->scoped_org_ids( $mask );
	}

	public static function unit_scope( int $org_id, int $mask = OrgScope::MANAGE_MASK ): ?array {
		if ( self::site_wide() ) {
			$root = ApparentRoot::filters() ? ApparentRoot::unit_in( $org_id ) : 0;
			return $root > 0 ? array( $root ) : null;
		}
		return self::scope()->unit_scope( $org_id, $mask );
	}

	public static function org_where( string $org_col ): SqlPart {
		$ids = self::org_ids();
		if ( null === $ids ) {
			return SqlPart::of( '' );
		}
		if ( array() === $ids ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		global $wpdb;
		return SqlPart::of( ' AND ' . SqlName::column( $org_col ) )->add( SqlPart::of( ' IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) );
	}

	public static function unit_where( string $org_col, string $unit_col, int $mask = OrgScope::MANAGE_MASK ): SqlPart {
		if ( self::site_wide() ) {
			$where = ApparentRoot::branch_where( $org_col );
			$node  = ApparentRoot::filters() ? ApparentRoot::resolve() : null;
			return null !== $node && 'unit' === $node['kind'] ? $where->add( \RoosterLMS\Orgs\OrgUnitRepository::subtree_where( $unit_col, array( $node['id'] ) ) ) : $where;
		}
		global $wpdb;
		$org_col = SqlName::column( $org_col );
		$scope   = self::scope();
		$whole   = array();
		$parts   = array();
		foreach ( $scope->scoped_org_ids( $mask ) as $org_id ) {
			$units = $scope->unit_scope( $org_id, $mask );
			if ( null === $units ) {
				$whole[] = $org_id;
				continue;
			}
			$where = \RoosterLMS\Orgs\OrgUnitRepository::subtree_where( $unit_col, $units );
			if ( ' AND 1 = 0' === $where->text() ) {
				continue;
			}
			$parts[] = SqlPart::of( '( ' . $org_col )->add( SqlPart::of( ' = %d', $org_id ) )->add( $where )->add( ' )' );
		}
		if ( array() !== $whole ) {
			array_unshift( $parts, SqlPart::of( $org_col )->add( SqlPart::of( ' IN (' . implode( ',', array_fill( 0, count( $whole ), '%d' ) ) . ')', $whole ) ) );
		}
		return array() === $parts ? SqlPart::of( ' AND 1 = 0' ) : SqlPart::of( ' AND ( ' )->add( SqlPart::join( ' OR ', $parts ) )->add( ' )' );
	}

	public static function site_wide(): bool {
		return current_user_can( AdminModule::ORGS_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
	}

	private static function scope(): OrgScope {
		return OrgScope::for_user( get_current_user_id() );
	}
}
