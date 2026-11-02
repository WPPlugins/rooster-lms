<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\SteeringResolver;

defined( 'ABSPATH' ) || exit;

final class SteeredAttempts {

	public static function steer_of( string|SqlPart $a ): SqlPart {
		global $wpdb;
		return SqlPart::of( '( SELECT ' )->add( SteeringResolver::steer_sql( 'rlb2p', self::column( $a, 'user_id' ), self::column( $a, 'course_id' ) ) )->add( SqlPart::of( ' FROM %i rlb2p', Db::table( 'progress' ) ) )->add( ' WHERE rlb2p.user_id = ' )->add( $a )->add( '.user_id AND rlb2p.course_id = ' )->add( $a )->add( '.course_id AND rlb2p.cycle = ' )->add( $a )->add( '.cycle )' );
	}

	private static function column( string|SqlPart $a, string $column ): SqlPart {
		return ( $a instanceof SqlPart ? $a : SqlPart::of( $a ) )->add( '.' . $column );
	}

	private static function pin_lost( string|SqlPart $a ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'NOT EXISTS ( SELECT 1' )->add( SqlPart::of( ' FROM %i rlb2g', Db::table( 'grants' ) ) )->add( ' WHERE rlb2g.org_id = ' )->add( $a )->add( '.org_id AND rlb2g.user_id = ' )->add( $a )->add( '.user_id AND rlb2g.course_id = ' )->add( $a )->add( '.course_id AND rlb2g.revoked_at IS NULL )' );
	}

	public static function predicate( string $a, string $org_expr ): SqlPart {
		return SqlPart::of( '( ' )->add( self::column( $a, 'org_id' ) )->add( ' IN (0, ' . $org_expr . ') OR NOT ' )->add( SteeringResolver::multi_member_sql( self::column( $a, 'user_id' ), $org_expr ) )->add( ' OR ( ' )->add( self::steer_of( $a ) )->add( ' = ' . $org_expr . ' AND ' )->add( self::pin_lost( $a ) )->add( ' ) )' );
	}

	public static function for_org( string $a, int $org_id, bool $multi ): SqlPart {
		if ( ! $multi || $org_id <= 0 ) {
			return SqlPart::of( '' );
		}
		return SqlPart::of( ' AND ' )->add( self::predicate( $a, (string) (int) $org_id ) );
	}

	public static function for_scope( string $a, string $m, array $multi ): SqlPart {
		$multi = array_values( array_unique( array_filter( array_map( 'intval', $multi ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $multi ) {
			return SqlPart::of( '' );
		}
		sort( $multi );
		return SqlPart::of( ' AND ( ' . $m . '.org_id NOT IN (' . implode( ',', $multi ) . ') OR ' )->add( self::predicate( $a, $m . '.org_id' ) )->add( ' )' );
	}

	public static function pinned( string|SqlPart $a, string $org_col, int $org_id, bool $multi ): SqlPart {
		global $wpdb;
		$own = SqlPart::of( SqlName::column( $org_col ) )->add( SqlPart::of( ' = %d', $org_id ) );
		if ( ! $multi || $org_id <= 0 ) {
			return $own;
		}
		$b = (string) (int) $org_id;
		return SqlPart::of( '( ' )->add( $own )->add( ' OR ( ' )->add( SteeringResolver::multi_member_sql( self::column( $a, 'user_id' ), $b ) )->add( ' AND ' )->add( self::steer_of( $a ) )->add( ' = ' . $b . ' AND ' )->add( self::pin_lost( $a ) )->add( ' ) )' );
	}

	public static function multi_org( int $org_id ): bool {
		if ( $org_id <= 0 ) {
			return false;
		}
		$user = get_current_user_id();
		if ( $user > 0 ) {
			$scope = \RoosterLMS\Orgs\OrgScope::for_user( $user );
			if ( 0 !== $scope->roles_in( $org_id ) ) {
				return $scope->multi_org( $org_id );
			}
		}
		return (bool) Services::org_repo()->get( $org_id )?->settings->multi_org;
	}

	public static function table(): SqlPart {
		global $wpdb;
		return SqlPart::of( '%i', Db::table( 'attempts' ) );
	}
}
