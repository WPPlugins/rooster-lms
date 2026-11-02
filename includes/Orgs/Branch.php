<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Branch {

	public static function where( OrgScope $scope, int $org_id, string $alias, int $mask, ?array $filter = null ): SqlPart {
		$roots = $scope->unit_scope( $org_id, $mask );
		if ( null === $roots && null === $filter ) {
			return SqlPart::of( '' );
		}
		if ( ! $scope->multi_unit( $org_id ) ) {
			return $scope->member_where( $org_id, $alias, $mask, $filter );
		}
		return self::in( $org_id, $alias, $roots, $filter );
	}

	public static function where_units( int $org_id, string $alias, ?array $roots, ?array $filter, bool $multi ): SqlPart {
		if ( null === $roots && null === $filter ) {
			return SqlPart::of( '' );
		}
		if ( ! $multi ) {
			$column = '' === $alias ? 'location_id' : $alias . '.location_id';
			return OrgUnitRepository::subtree_where( $column, $roots )->add( OrgUnitRepository::subtree_where( $column, $filter ) );
		}
		return self::in( $org_id, $alias, $roots, $filter );
	}

	public static function source( OrgScope $scope, int $org_id, int $mask, ?array $filter = null ): ?SqlPart {
		$roots = $scope->unit_scope( $org_id, $mask );
		if ( null === $roots && null === $filter ) {
			return null;
		}
		if ( $scope->multi_unit( $org_id ) ) {
			return $scope->member_source( $org_id, $mask, $filter );
		}
		$roots  = null === $roots ? null : CourseRepository::ids( $roots );
		$filter = null === $filter ? null : CourseRepository::ids( $filter );
		if ( array() === $roots || array() === $filter ) {
			return SqlPart::of( ' (SELECT 0 AS user_id FROM DUAL WHERE 1 = 0) rls' );
		}
		global $wpdb;
		return SqlPart::of( ' (SELECT rlbm.user_id FROM %i rlbm WHERE rlbm.org_id = %d AND rlbm.left_at IS NULL', Db::table( 'org_members' ), $org_id )->add( OrgUnitRepository::subtree_where( 'rlbm.location_id', $roots ) )->add( OrgUnitRepository::subtree_where( 'rlbm.location_id', $filter ) )->add( ') rls' );
	}

	private static function in( int $org_id, string $alias, ?array $roots, ?array $filter ): SqlPart {
		if ( ( null !== $roots && array() === CourseRepository::ids( $roots ) ) || ( null !== $filter && array() === CourseRepository::ids( $filter ) ) ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		global $wpdb;
		$m = PlacementRepository::member_ref( $alias );
		return SqlPart::of( ' AND ' . $m )->add( SqlPart::of( '.org_id = %d AND ', $org_id ) )->add( $m . '.user_id IN (SELECT rls.user_id FROM' )->add( OrgScope::source_sql( $org_id, $roots, $filter, true ) )->add( ')' );
	}
}
