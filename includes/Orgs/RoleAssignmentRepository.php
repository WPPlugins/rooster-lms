<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class RoleAssignmentRepository {

	private array $open_by_user = array();

	public function for_org( OrgScope $scope, int $org_id, int $unit_id = 0, int $user_id = 0, bool $history = false ): array {
		$where = $scope->unit_where( $org_id, 'ra.unit_id', OrgScope::MANAGE_MASK );
		if ( ' AND 1 = 0' === $where->text() || $org_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT ra.* FROM %i ra WHERE ra.org_id = %d', Db::table( 'role_assignments' ), $org_id );
		if ( $unit_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND ra.unit_id = %d', $unit_id ) );
		}
		if ( $user_id > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND ra.user_id = %d', $user_id ) );
		}
		if ( ! $history ) {
			$sql = $sql->add( ' AND ra.open_slot = 1' );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( $where )->add( ' ORDER BY ra.unit_id, ra.user_id, ra.id' ) ) as $row ) {
			$out[] = RoleAssignment::from_row( $row );
		}
		return $out;
	}

	public function open_for_user( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( ! isset( $this->open_by_user[ $user_id ] ) ) {
			$this->open_by_user[ $user_id ] = array();
			foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND open_slot = 1 ORDER BY org_id, unit_id, id', Db::table( 'role_assignments' ), $user_id ) as $row ) {
				$this->open_by_user[ $user_id ][] = RoleAssignment::from_row( $row );
			}
		}
		return $this->open_by_user[ $user_id ];
	}

	public function get( int $id ): ?RoleAssignment {
		if ( $id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'role_assignments' ), $id );
		return null === $row ? null : RoleAssignment::from_row( $row );
	}

	public function forget( ?int $user_id = null ): void {
		if ( null === $user_id ) {
			$this->open_by_user = array();
			return;
		}
		unset( $this->open_by_user[ $user_id ] );
	}
}
