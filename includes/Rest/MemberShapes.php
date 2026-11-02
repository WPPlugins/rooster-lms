<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Core\Capabilities;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\Orgs\InForce;
use RoosterLMS\Orgs\Membership;
use RoosterLMS\Orgs\MemberRow;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\RoleAssignment;

defined( 'ABSPATH' ) || exit;

final class MemberShapes {

	public static function for_rows( OrgScope $scope, int $org, array $rows, string $lang ): array {
		if ( ! $scope->multi_unit( $org ) || array() === $rows ) {
			return array();
		}
		$ids = array();
		foreach ( $rows as $row ) {
			foreach ( $row->units as $unit ) {
				$ids[] = (int) $unit['id'];
			}
		}
		$labels   = self::labels( $ids, $lang );
		$assigned = self::assignments( $scope, $org, array_map( static fn( MemberRow $r ): int => $r->membership->user_id, $rows ) );
		$out      = array();
		foreach ( $rows as $row ) {
			$user         = $row->membership->user_id;
			$out[ $user ] = array(
				'units'       => self::units( $row->units, $labels ),
				'can_edit'    => Capabilities::can_edit_member( $scope, $org, $row, $assigned[ $user ] ?? array() ),
				'location_id' => self::primary( $row->units ),
			);
		}
		return $out;
	}

	public static function for_member( OrgScope $scope, int $org, Membership $membership, string $lang ): array {
		if ( ! $scope->multi_unit( $org ) || ! $membership->is_current() ) {
			return array();
		}
		$user = $membership->user_id;
		$facts   = OrgScope::target( $org, $user );
		$wide    = null === $scope->unit_scope( $org, OrgScope::MANAGE_MASK );
		$units   = array();
		$covered = true;
		foreach ( Services::placement_repo()->units_of( $org, $user ) as $unit ) {
			if ( $wide || $scope->can_manage_unit( $org, $unit ) ) {
				$units[] = array(
					'id'      => $unit,
					'primary' => $unit === $membership->location_id,
				);
			} else {
				$covered = false;
			}
		}
		$row = new MemberRow( $membership, '', '', 'active', $units, $covered );
		return array(
			'units'       => self::units( $units, self::labels( array_column( $units, 'id' ), $lang ) ),
			'can_edit'    => Capabilities::can_edit_member( $scope, $org, $row, $facts['units'] ),
			'location_id' => self::primary( $units ),
		);
	}

	private static function primary( array $units ): int {
		foreach ( $units as $unit ) {
			if ( ! empty( $unit['primary'] ) ) {
				return (int) $unit['id'];
			}
		}
		return 0;
	}

	private static function units( array $units, array $labels ): array {
		$out = array();
		foreach ( $units as $unit ) {
			$out[] = array(
				'id'      => (int) $unit['id'],
				'label'   => (string) ( $labels[ (int) $unit['id'] ] ?? '' ),
				'primary' => (bool) $unit['primary'],
			);
		}
		return $out;
	}

	private static function labels( array $ids, string $lang ): array {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		return Services::org_unit_repo()->names( $ids, Strings::writes_stored( $lang ) ? '' : $lang );
	}

	public static function assignments( OrgScope $scope, int $org, array $user_ids ): array {
		$user_ids = CourseRepository::ids( $user_ids );
		if ( array() === $user_ids || $scope->is_site_wide() || $scope->can_manage( $org ) ) {
			return array();
		}
		global $wpdb;
		$out   = array();
		$rows  = Db::rows( SqlPart::of( 'SELECT ra.user_id, ra.unit_id, ra.roles FROM %i ra', Db::table( 'role_assignments' ) )->add( InForce::join( 'ra' ) )->add( SqlPart::of( ' WHERE ra.org_id = %d AND ra.user_id IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ')', array_merge( array( $org ), $user_ids ) ) )->add( InForce::where( 'ra', InForce::day( $org ) ) ) );
		$units = array();
		foreach ( $rows as $row ) {
			$user                  = (int) $row['user_id'];
			$unit                  = (int) $row['unit_id'];
			$out[ $user ][ $unit ] = ( $out[ $user ][ $unit ] ?? 0 ) | ( (int) $row['roles'] & RoleAssignment::ROLES );
			$units[]               = $unit;
		}
		$scope->prime_units( $units );
		return $out;
	}
}
