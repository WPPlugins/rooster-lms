<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class UnitAuthority {

	public const CHAIN = 1;

	public const ORG_WIDE = 2;

	public const PENDING = 4;

	public const CUT_AR = 8;

	public const STAFF = 16;

	public const ORG_WIDE_DISTANCE = 65535;

	private static array $memo = array();

	public static function holders( int $org_id, array $unit_ids, int $mask, int $flags = self::CHAIN | self::ORG_WIDE ): array {
		$units = array();
		foreach ( $unit_ids as $unit ) {
			$units[ max( 0, (int) $unit ) ] = max( 0, (int) $unit );
		}
		$out  = array_fill_keys( array_values( $units ), array() );
		$mask = $mask & RoleAssignment::ROLES;
		if ( array() === $units || 0 === $mask || ! InForce::org_active( $org_id, ( $flags & self::PENDING ) !== 0 ) ) {
			return $out;
		}
		$org  = Services::org_repo()->get( $org_id );
		$day  = InForce::day_in( null === $org ? '' : $org->timezone );
		$cut  = ( $flags & self::CUT_AR ) !== 0 ? ApparentRoot::unit_in( $org_id ) : 0;
		$key  = $org_id . '|' . $mask . '|' . ( $flags & ~self::PENDING ) . '|' . $day . '|' . $cut;
		$memo = self::$memo[ $key ] ?? array();
		$wide = ( $flags & self::ORG_WIDE ) !== 0 && 0 === $cut;
		$miss = array();
		foreach ( $units as $unit ) {
			if ( $unit > 0 && ! isset( $memo[ $unit ] ) ) {
				$miss[] = $unit;
			}
		}
		$parts = array();
		$args  = array();
		global $wpdb;
		$staff = static fn( string $alias ): SqlPart => ( $flags & self::STAFF ) !== 0 ? SqlPart::of( ' AND ' . $alias )->add( SqlPart::of( '.status = %d AND ( ', MemberStatus::ACTIVE->value ) )->add( $alias . '.active_until IS NULL OR ' . $alias )->add( SqlPart::of( '.active_until >= %s )', $day ) ) : SqlPart::of( '' );
		if ( array() !== $miss ) {
			$above   = 0 !== $cut ? array_map( 'intval', ApparentRoot::units_above( $org_id ) ) : array();
			$parts[] = SqlPart::of( 'SELECT p.descendant_id AS rl_for, ra.unit_id, p.depth AS distance, ra.user_id, ra.roles FROM %i p JOIN %i ra ON ra.unit_id = p.ancestor_id AND ra.open_slot = 1', Db::table( 'org_unit_paths' ), Db::table( 'role_assignments' ) )->add( InForce::join( 'ra' ) )->add( ' WHERE p.descendant_id IN (' . implode( ',', array_map( 'intval', $miss ) ) . ')' )->add( SqlPart::of( ' AND ra.org_id = %d', $org_id ) )->add( ' AND ra.roles IN (' . MemberRole::values_sql( $mask ) . ')' )->add( InForce::sql( 'ra', $day ) )->add( $staff( 'ra_m' )->add( ( ( $flags & self::CHAIN ) === 0 ? ' AND p.depth = 0' : '' ) . ( array() !== $above ? ' AND ra.unit_id NOT IN (' . implode( ',', $above ) . ')' : '' ) ) );
		}
		if ( $wide && ! isset( $memo['wide'] ) ) {
			$parts[] = SqlPart::of( 'SELECT 0 AS rl_for, 0 AS unit_id, %d AS distance, w.user_id, w.roles FROM %i w WHERE w.org_id = %d AND w.left_at IS NULL', self::ORG_WIDE_DISTANCE, Db::table( 'org_members' ), $org_id )->add( SqlPart::of( ' AND w.roles IN (' . MemberRole::values_sql( $mask ) . ')' )->add( $staff( 'w' ) ) );
		}
		if ( array() !== $parts ) {
			$rows = Db::rows( SqlPart::join( ' UNION ALL ', $parts )->add( ' /* outside-tx */' ) );
			self::drop_strangers( $rows );
			foreach ( $miss as $unit ) {
				$memo[ $unit ] = array();
			}
			if ( $wide && ! isset( $memo['wide'] ) ) {
				$memo['wide'] = array();
			}
			foreach ( $rows as $row ) {
				$holder = array(
					'user_id'  => (int) $row['user_id'],
					'unit_id'  => (int) $row['unit_id'],
					'distance' => (int) $row['distance'],
					'roles'    => (int) $row['roles'] & RoleAssignment::ROLES,
				);
				if ( 0 === (int) $row['rl_for'] && 0 === $holder['unit_id'] ) {
					$memo['wide'][] = $holder;
				} else {
					$memo[ (int) $row['rl_for'] ][] = $holder;
				}
			}
			self::$memo[ $key ] = $memo;
		}
		foreach ( $units as $unit ) {
			$list = ( $unit > 0 ? $memo[ $unit ] ?? array() : array() );
			if ( $wide ) {
				$list = array_merge( $list, $memo['wide'] ?? array() );
			}
			usort(
				$list,
				static fn( array $a, array $b ): int => array( $a['distance'], $a['user_id'], $a['unit_id'] ) <=> array( $b['distance'], $b['user_id'], $b['unit_id'] )
			);
			$out[ $unit ] = $list;
		}
		return $out;
	}

	public static function notify_flags( int $org_id ): int {
		$org   = $org_id > 0 ? Services::org_repo()->get( $org_id ) : null;
		$above = null !== $org && $org->settings->notify_above_root;
		return self::CHAIN | self::ORG_WIDE | self::STAFF | ( $above ? 0 : self::CUT_AR );
	}

	public static function nearest( array $holders ): array {
		$out = array();
		foreach ( $holders as $unit => $list ) {
			$min          = array() === $list ? 0 : min( array_column( $list, 'distance' ) );
			$out[ $unit ] = array_values( array_filter( $list, static fn( array $h ): bool => $h['distance'] === $min ) );
		}
		return $out;
	}

	public static function users( array $holders ): array {
		$ids = array();
		foreach ( $holders as $list ) {
			foreach ( $list as $holder ) {
				$ids[ $holder['user_id'] ] = $holder['user_id'];
			}
		}
		$ids = array_values( $ids );
		sort( $ids );
		return $ids;
	}

	public static function reset(): void {
		self::$memo = array();
	}

	private static function drop_strangers( array &$rows ): void {
		if ( ! is_multisite() || array() === $rows ) {
			return;
		}
		$ids = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) ) );
		cache_users( $ids );
		$keep = array();
		foreach ( $ids as $id ) {
			$keep[ $id ] = is_user_member_of_blog( $id );
		}
		$rows = array_values( array_filter( $rows, static fn( array $r ): bool => $keep[ (int) $r['user_id'] ] ?? false ) );
	}
}
