<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Migrator;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class PlacementRepository {

	private array $units = array();

	public static function member_ref( string $alias ): string {
		return '' === $alias ? Db::table( 'org_members' ) : $alias;
	}

	public function units_of( int $org_id, int $user_id ): array {
		if ( $org_id <= 0 || $user_id <= 0 ) {
			return array();
		}
		$key = $org_id . ':' . $user_id;
		if ( isset( $this->units[ $key ] ) ) {
			return $this->units[ $key ];
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT m.location_id AS unit_id, 0 AS rl_order FROM %i m WHERE m.org_id = %d AND m.user_id = %d AND m.left_at IS NULL AND m.location_id IS NOT NULL', Db::table( 'org_members' ), $org_id, $user_id );
		if ( Migrator::placements_ready() ) {
			$sql = $sql->add( SqlPart::of( ' UNION ALL SELECT x.unit_id, x.id AS rl_order FROM %i x JOIN %i mx ON mx.org_id = x.org_id AND mx.user_id = x.user_id AND mx.left_at IS NULL WHERE x.org_id = %d AND x.user_id = %d AND x.open_slot = 1', Db::table( 'member_placements' ), Db::table( 'org_members' ), $org_id, $user_id ) );
		}
		$out = array();
		foreach ( Db::rows( $sql->add( ' ORDER BY rl_order' ) ) as $row ) {
			$unit = (int) $row['unit_id'];
			if ( $unit > 0 && ! in_array( $unit, $out, true ) ) {
				$out[] = $unit;
			}
		}
		$this->units[ $key ] = $out;
		return $out;
	}

	public function for_members( int $org_id, array $user_ids, ?array $scope ): array {
		$users = CourseRepository::ids( $user_ids );
		if ( $org_id <= 0 || array() === $users || ! Migrator::placements_ready() ) {
			return array();
		}
		global $wpdb;
		$in_m = null === $scope ? SqlPart::of( '1' ) : SqlPart::of( '( CASE WHEN 1 = 1' )->add( OrgUnitRepository::subtree_where( 'm.location_id', $scope ) )->add( ' THEN 1 ELSE 0 END )' );
		$in_x = null === $scope ? SqlPart::of( '1' ) : SqlPart::of( '( CASE WHEN 1 = 1' )->add( OrgUnitRepository::subtree_where( 'x.unit_id', $scope ) )->add( ' THEN 1 ELSE 0 END )' );
		$sql  = SqlPart::of( "SELECT t.user_id, GROUP_CONCAT( CASE WHEN t.rl_in = 1 THEN CONCAT( t.rl_primary, ':', t.unit_id ) END ORDER BY t.rl_primary DESC, t.rl_order SEPARATOR ',' ) AS rl_units, ( SUM( t.rl_in ) = COUNT(*) ) AS rl_covered FROM (" . ' SELECT m.user_id, m.location_id AS unit_id, 1 AS rl_primary, 0 AS rl_order, ' )->add( $in_m )->add( SqlPart::of( ' AS rl_in FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL AND m.location_id IS NOT NULL AND m.user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_members' ), $org_id ), $users ) ) )->add( ' UNION ALL SELECT x.user_id, x.unit_id, 0 AS rl_primary, x.id AS rl_order, ' )->add( $in_x )->add( SqlPart::of( ' AS rl_in FROM %i x WHERE x.org_id = %d AND x.open_slot = 1 AND x.user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ')', array_merge( array( Db::table( 'member_placements' ), $org_id ), $users ) ) )->add( ' ) t GROUP BY t.user_id' );
		$out  = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$units = array();
			$seen  = array();
			foreach ( '' === (string) ( $row['rl_units'] ?? '' ) ? array() : explode( ',', (string) $row['rl_units'] ) as $pair ) {
				$parts = explode( ':', $pair );
				$unit  = (int) ( $parts[1] ?? 0 );
				if ( $unit > 0 && ! isset( $seen[ $unit ] ) ) {
					$seen[ $unit ] = true;
					$units[]       = array(
						'unit'    => $unit,
						'primary' => '1' === $parts[0],
					);
				}
			}
			$out[ (int) $row['user_id'] ] = array(
				'units'   => $units,
				'covered' => 1 === (int) $row['rl_covered'],
			);
		}
		return $out;
	}

	public function counts_by_unit( int $org_id, ?array $scope = null ): array {
		if ( $org_id <= 0 || ! Migrator::placements_ready() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT t.rl_unit, SUM(t.n) AS n FROM ( ' )->add( $this->people_by_unit_sql( $org_id, $scope ) )->add( ' ) t GROUP BY t.rl_unit HAVING SUM(t.n) > 0' ) ) as $row ) {
			$out[ (int) $row['rl_unit'] ] = (int) $row['n'];
		}
		return $out;
	}

	public function unit_people_sql( int $org_id, ?array $scope, int $role_mask = 0 ): SqlPart {
		global $wpdb;
		$roles = static fn( string $alias ): SqlPart => $role_mask > 0 ? SqlPart::of( ' AND ( ' . $alias )->add( SqlPart::of( '.roles & %d ) <> 0', $role_mask ) ) : SqlPart::of( '' );
		$sql   = SqlPart::of( 'SELECT COALESCE(m.location_id, 0) AS rl_unit, m.user_id FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL', Db::table( 'org_members' ), $org_id )->add( $roles( 'm' ) )->add( null === $scope ? SqlPart::of( '' ) : SqlPart::of( ' AND m.location_id IS NOT NULL' )->add( OrgUnitRepository::subtree_where( 'm.location_id', $scope ) ) );
		if ( Migrator::placements_ready() ) {
			$sql = $sql->add( SqlPart::of( ' UNION ALL SELECT x.unit_id AS rl_unit, x.user_id FROM %i x JOIN %i mx ON mx.org_id = x.org_id AND mx.user_id = x.user_id AND mx.left_at IS NULL WHERE x.org_id = %d AND x.open_slot = 1', Db::table( 'member_placements' ), Db::table( 'org_members' ), $org_id )->add( $roles( 'mx' ) )->add( OrgUnitRepository::subtree_where( 'x.unit_id', $scope ) ) );
		}
		return $sql;
	}

	public function people_by_unit_sql( int $org_id, ?array $scope, int $role_mask = 0 ): SqlPart {
		global $wpdb;
		$roles  = static fn( string $alias ): SqlPart => $role_mask > 0 ? SqlPart::of( ' AND ( ' . $alias )->add( SqlPart::of( '.roles & %d ) <> 0', $role_mask ) ) : SqlPart::of( '' );
		$stored = 0 === $role_mask ? \RoosterLMS\Reports\UnitRollup::unit_primaries_sql( $org_id, $scope ) : array(
			'stored' => SqlPart::of( '' ),
			'guard'  => SqlPart::of( '' ),
		);
		$sql    = $stored['stored']->add( SqlPart::of( 'SELECT COALESCE(m.location_id, 0) AS rl_unit, COUNT(*) AS n FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL', Db::table( 'org_members' ), $org_id ) )->add( $roles( 'm' ) )->add( null === $scope ? SqlPart::of( '' ) : SqlPart::of( ' AND m.location_id IS NOT NULL' )->add( OrgUnitRepository::subtree_where( 'm.location_id', $scope ) ) )->add( $stored['guard']->add( ' GROUP BY m.location_id' ) );
		if ( Migrator::placements_ready() ) {
			$sql = $sql->add( SqlPart::of( ' UNION ALL SELECT x.unit_id AS rl_unit, COUNT(*) AS n FROM %i x JOIN %i mx ON mx.org_id = x.org_id AND mx.user_id = x.user_id AND mx.left_at IS NULL WHERE x.org_id = %d AND x.open_slot = 1 AND NOT ( mx.location_id <=> x.unit_id )', Db::table( 'member_placements' ), Db::table( 'org_members' ), $org_id )->add( $roles( 'mx' ) )->add( OrgUnitRepository::subtree_where( 'x.unit_id', $scope ) )->add( ' GROUP BY x.unit_id' ) );
		}
		return $sql;
	}

	public function extras_by_unit_sql( int $org_id ): SqlPart {
		if ( ! Migrator::placements_ready() ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( 'SELECT x.unit_id AS rl_unit, COUNT(*) AS n FROM %i x JOIN %i mx ON mx.org_id = x.org_id AND mx.user_id = x.user_id AND mx.left_at IS NULL WHERE x.org_id = %d AND x.open_slot = 1 AND NOT ( mx.location_id <=> x.unit_id ) GROUP BY x.unit_id', Db::table( 'member_placements' ), Db::table( 'org_members' ), $org_id );
	}

	public function extras_count( int $org_id ): int {
		if ( $org_id <= 0 || ! Migrator::placements_ready() ) {
			return 0;
		}
		return (int) Db::value( 'SELECT COUNT(DISTINCT user_id) FROM %i WHERE org_id = %d AND open_slot = 1', Db::table( 'member_placements' ), $org_id );
	}

	public function has_extras_locked( int $org_id ): bool {
		if ( $org_id <= 0 || ! Migrator::placements_ready() ) {
			return false;
		}
		return null !== Db::value( 'SELECT id FROM %i WHERE org_id = %d AND open_slot = 1 LIMIT 1 LOCK IN SHARE MODE', Db::table( 'member_placements' ), $org_id );
	}

	public function has_extras_where( string $alias, ?array $scope = null ): SqlPart {
		global $wpdb;
		$m = self::member_ref( $alias );
		if ( null === $scope ) {
			return SqlPart::of( ' AND EXISTS ( SELECT 1 FROM %i rlhx WHERE rlhx.org_id = ', Db::table( 'member_placements' ) )->add( $m . '.org_id AND rlhx.user_id = ' . $m . '.user_id AND rlhx.open_slot = 1 )' );
		}
		if ( array() === CourseRepository::ids( $scope ) ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		$column = '' === $alias ? 'location_id' : $alias . '.location_id';
		return SqlPart::of( ' AND ( ( CASE WHEN 1 = 1' )->add( OrgUnitRepository::subtree_where( $column, $scope ) )->add( ' THEN 1 ELSE 0 END )' )->add( SqlPart::of( ' + ( SELECT COUNT(*) FROM %i rlhx WHERE rlhx.org_id = ', Db::table( 'member_placements' ) ) )->add( $m . '.org_id AND rlhx.user_id = ' . $m . '.user_id AND rlhx.open_slot = 1' )->add( OrgUnitRepository::subtree_where( 'rlhx.unit_id', $scope ) )->add( ' ) ) >= 2' );
	}

	public function open_extras_at_sql( string $unit_col ): SqlPart {
		if ( ! Migrator::placements_ready() ) {
			return SqlPart::of( '0' );
		}
		global $wpdb;
		return SqlPart::of( '( SELECT COUNT(*) FROM %i rlax JOIN %i rlam ON rlam.org_id = rlax.org_id AND rlam.user_id = rlax.user_id AND rlam.left_at IS NULL WHERE rlax.unit_id = ', Db::table( 'member_placements' ), Db::table( 'org_members' ) )->add( SqlName::column( $unit_col ) . ' AND rlax.open_slot = 1 )' );
	}

	public function pool_extras_only_sql( string $unit_col, string $org_col, int $role_mask = 0 ): SqlPart {
		if ( ! Migrator::placements_ready() ) {
			return SqlPart::of( '0' );
		}
		global $wpdb;
		$roles    = $role_mask > 0 ? SqlPart::of( ' AND ( rlpm.roles & %d ) <> 0', $role_mask ) : SqlPart::of( '' );
		$unit_col = SqlName::column( $unit_col );
		return SqlPart::of( '( SELECT COUNT(DISTINCT rlpx.user_id) FROM %i rlpx JOIN %i rlpp ON rlpp.descendant_id = rlpx.unit_id JOIN %i rlpm ON rlpm.org_id = rlpx.org_id AND rlpm.user_id = rlpx.user_id AND rlpm.left_at IS NULL', Db::table( 'member_placements' ), Db::table( 'org_unit_paths' ), Db::table( 'org_members' ) )->add( $roles )->add( ' WHERE rlpp.ancestor_id = ' . $unit_col . ' AND rlpx.org_id = ' . SqlName::column( $org_col ) . ' AND rlpx.open_slot = 1' )->add( SqlPart::of( ' AND NOT EXISTS ( SELECT 1 FROM %i rlpq WHERE rlpq.ancestor_id = ', Db::table( 'org_unit_paths' ) ) )->add( $unit_col . ' AND rlpq.descendant_id = rlpm.location_id ) )' );
	}

	public function first_unit_sql( string $alias, ?array $scope = null ): SqlPart {
		$m      = self::member_ref( $alias );
		$column = '' === $alias ? 'location_id' : $alias . '.location_id';
		if ( null === $scope ) {
			return SqlPart::of( $column );
		}
		global $wpdb;
		return SqlPart::of( 'COALESCE( CASE WHEN 1 = 1' )->add( OrgUnitRepository::subtree_where( $column, $scope ) )->add( ' THEN ' . $column . ' END, ' )->add( SqlPart::of( '( SELECT rlfx.unit_id FROM %i rlfx WHERE rlfx.org_id = ', Db::table( 'member_placements' ) ) )->add( $m . '.org_id AND rlfx.user_id = ' . $m . '.user_id AND rlfx.open_slot = 1' )->add( OrgUnitRepository::subtree_where( 'rlfx.unit_id', $scope ) )->add( ' ORDER BY rlfx.id LIMIT 1 ) )' );
	}

	public function units_in_scope_columns( string $alias, ?array $scope = null ): SqlPart {
		global $wpdb;
		$m       = self::member_ref( $alias );
		$column  = '' === $alias ? 'location_id' : $alias . '.location_id';
		$primary = null === $scope ? SqlPart::of( $column ) : SqlPart::of( 'CASE WHEN 1 = 1' )->add( OrgUnitRepository::subtree_where( $column, $scope ) )->add( ' THEN ' . $column . ' END' );
		return $primary->add( ' AS rl_unit_primary, ' )->add( SqlPart::of( '( SELECT GROUP_CONCAT( rlux.unit_id ORDER BY rlux.id ) FROM %i rlux WHERE rlux.org_id = ', Db::table( 'member_placements' ) ) )->add( $m . '.org_id AND rlux.user_id = ' . $m . '.user_id AND rlux.open_slot = 1' )->add( OrgUnitRepository::subtree_where( 'rlux.unit_id', $scope ) )->add( ' ) AS rl_unit_extras' );
	}

	public static function units_from_row( array $row ): ?array {
		if ( ! array_key_exists( 'rl_unit_primary', $row ) && ! array_key_exists( 'rl_unit_extras', $row ) ) {
			return null;
		}
		$out  = array();
		$seen = array();
		if ( null !== $row['rl_unit_primary'] && (int) $row['rl_unit_primary'] > 0 ) {
			$seen[ (int) $row['rl_unit_primary'] ] = true;
			$out[]                                 = array(
				'unit'    => (int) $row['rl_unit_primary'],
				'primary' => true,
			);
		}
		foreach ( null === $row['rl_unit_extras'] ? array() : explode( ',', (string) $row['rl_unit_extras'] ) as $id ) {
			$unit = (int) $id;
			if ( $unit > 0 && ! isset( $seen[ $unit ] ) ) {
				$seen[ $unit ] = true;
				$out[]         = array(
					'unit'    => $unit,
					'primary' => false,
				);
			}
		}
		return $out;
	}

	public function pool_rows_locked( int $org_id, array $pools, int $exclude_user ): array {
		$pools = CourseRepository::ids( $pools );
		if ( $org_id <= 0 || array() === $pools || ! Migrator::placements_ready() ) {
			return array();
		}
		$rows = Db::rows(

				'SELECT p.ancestor_id, x.user_id FROM %i x JOIN %i m ON m.org_id = x.org_id AND m.user_id = x.user_id AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 JOIN %i p ON p.descendant_id = x.unit_id WHERE x.org_id = %d AND x.open_slot = 1 AND x.user_id <> %d AND p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $pools ), '%d' ) ) . ') LOCK IN SHARE MODE',
				array_merge( array( Db::table( 'member_placements' ), Db::table( 'org_members' ), MemberRole::LEARNER->value, Db::table( 'org_unit_paths' ), $org_id, $exclude_user ), $pools )

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'pool' => (int) $row['ancestor_id'],
				'user' => (int) $row['user_id'],
			);
		}
		return $out;
	}

	public function user_ids_in_subtrees( int $org_id, array $unit_ids ): array {
		return $this->members_in_subtrees( $org_id, $unit_ids, 0 );
	}

	public function members_in_subtrees( int $org_id, array $unit_ids, int $role_mask = 0 ): array {
		$units = CourseRepository::ids( $unit_ids );
		if ( $org_id <= 0 || array() === $units ) {
			return array();
		}
		global $wpdb;
		$roles = $role_mask > 0 ? SqlPart::of( ' AND ( m.roles & %d ) <> 0', $role_mask ) : SqlPart::of( '' );
		$sql   = SqlPart::of( 'SELECT m.user_id FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL', Db::table( 'org_members' ), $org_id )->add( $roles )->add( OrgUnitRepository::subtree_where( 'm.location_id', $units ) );
		if ( Migrator::placements_ready() ) {
			$sql = $sql->add( SqlPart::of( ' UNION SELECT m.user_id FROM %i x JOIN %i m ON m.org_id = x.org_id AND m.user_id = x.user_id AND m.left_at IS NULL WHERE x.org_id = %d AND x.open_slot = 1', Db::table( 'member_placements' ), Db::table( 'org_members' ), $org_id )->add( $roles )->add( OrgUnitRepository::subtree_where( 'x.unit_id', $units ) ) );
		}
		return array_values( array_unique( array_map( 'intval', Db::col( $sql->add( ' ORDER BY user_id' ) ) ) ) );
	}

	public function held_by_level( int $org_id, array $depths, int $unit_id = 0 ): array {
		return $this->held( $org_id, 'depth', $depths, $unit_id );
	}

	public function held_by_type( int $org_id, array $type_ids, int $unit_id = 0 ): array {
		return $this->held( $org_id, 'type_id', $type_ids, $unit_id );
	}

	private function held( int $org_id, string $column, array $keys, int $unit_id ): array {
		$keys = array_values( array_unique( array_map( 'intval', $keys ) ) );
		if ( $org_id <= 0 || array() === $keys || ! Migrator::placements_ready() ) {
			return array();
		}
		global $wpdb;
		$subtree = $unit_id > 0 ? SqlPart::of( ' AND u.id IN (SELECT rlp.descendant_id FROM %i rlp WHERE rlp.ancestor_id = %d)', Db::table( 'org_unit_paths' ), $unit_id ) : SqlPart::of( '' );
		$column  = SqlName::column( $column );
		$sql     = SqlPart::of( 'SELECT u.' . $column . ' AS rl_key, COUNT(*) AS n' )->add( SqlPart::of( ' FROM %i x JOIN %i mx ON mx.org_id = x.org_id AND mx.user_id = x.user_id AND mx.left_at IS NULL JOIN %i u ON u.id = x.unit_id WHERE x.org_id = %d AND x.open_slot = 1 AND u.state = %d AND u.', Db::table( 'member_placements' ), Db::table( 'org_members' ), Db::table( 'org_units' ), $org_id, OrgUnit::ACTIVE ) )->add( $column )->add( SqlPart::of( ' IN (' . implode( ',', array_fill( 0, count( $keys ), '%d' ) ) . ')', $keys ) );
		$out     = array();
		foreach ( Db::rows( $sql->add( $subtree )->add( ' GROUP BY u.' . $column ) ) as $row ) {
			$out[ (int) $row['rl_key'] ] = (int) $row['n'];
		}
		return $out;
	}

	public function rows_at_unit_locked( int $unit_id ): array {
		if ( $unit_id <= 0 || ! Migrator::placements_ready() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, org_id, user_id, unit_id, open_slot, joined_at, left_at, added_by, ended_by FROM %i WHERE unit_id = %d AND open_slot = 1 ORDER BY id FOR UPDATE', Db::table( 'member_placements' ), $unit_id ) as $row ) {
			$out[] = Placement::from_row( $row );
		}
		return $out;
	}

	public function uses_at_unit_locked( int $unit_id ): int {
		if ( $unit_id <= 0 || ! Migrator::placements_ready() ) {
			return 0;
		}
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE unit_id = %d LOCK IN SHARE MODE', Db::table( 'member_placements' ), $unit_id );
	}

	public function ended_of( int $org_id, int $user_id ): array {
		if ( $org_id <= 0 || $user_id <= 0 || ! Migrator::placements_ready() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, org_id, user_id, unit_id, open_slot, joined_at, left_at, added_by, ended_by FROM %i WHERE org_id = %d AND user_id = %d AND open_slot IS NULL ORDER BY id DESC LIMIT 100', Db::table( 'member_placements' ), $org_id, $user_id ) as $row ) {
			$out[] = Placement::from_row( $row );
		}
		return $out;
	}

	public function forget( int $user_id = 0 ): void {
		if ( $user_id <= 0 ) {
			$this->units = array();
			return;
		}
		foreach ( array_keys( $this->units ) as $key ) {
			if ( str_ends_with( (string) $key, ':' . $user_id ) ) {
				unset( $this->units[ $key ] );
			}
		}
	}

	public function rows_of_locked( int $org_id, int $user_id ): array {
		if ( $org_id <= 0 || $user_id <= 0 || ! Migrator::placements_ready() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, org_id, user_id, unit_id, open_slot, joined_at, left_at, added_by, ended_by FROM %i WHERE org_id = %d AND user_id = %d AND open_slot = 1 ORDER BY id FOR UPDATE', Db::table( 'member_placements' ), $org_id, $user_id ) as $row ) {
			$out[] = Placement::from_row( $row );
		}
		return $out;
	}

	public function rows_of_person_locked( int $org_id, int $user_id ): array {
		if ( $org_id <= 0 || $user_id <= 0 || ! Migrator::placements_ready() ) {
			return array();
		}
		$ids = CourseRepository::ids( Db::col( 'SELECT id FROM %i WHERE org_id = %d AND user_id = %d AND open_slot = 1', Db::table( 'member_placements' ), $org_id, $user_id ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, org_id, user_id, unit_id, open_slot, joined_at, left_at, added_by, ended_by FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND open_slot = 1 ORDER BY id FOR UPDATE', array_merge( array( Db::table( 'member_placements' ) ), $ids ) ) as $row ) {
			$out[] = Placement::from_row( $row );
		}
		return $out;
	}

	public function rows_of_users_locked( int $org_id, array $user_ids ): array {
		$users = CourseRepository::ids( $user_ids );
		if ( $org_id <= 0 || array() === $users || ! Migrator::placements_ready() ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, org_id, user_id, unit_id, open_slot, joined_at, left_at, added_by, ended_by FROM %i WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND open_slot = 1 ORDER BY user_id, id FOR UPDATE', array_merge( array( Db::table( 'member_placements' ), $org_id ), $users ) ) as $row ) {
			$out[ (int) $row['user_id'] ][] = Placement::from_row( $row );
		}
		return $out;
	}

	public function members_with_extras_at( int $org_id, int $unit_id ): array {
		if ( $org_id <= 0 || $unit_id <= 0 || ! Migrator::placements_ready() ) {
			return array();
		}
		return array_map( 'intval', Db::col( 'SELECT DISTINCT m.user_id FROM %i m JOIN %i x ON x.org_id = m.org_id AND x.user_id = m.user_id AND x.open_slot = 1 WHERE m.org_id = %d AND m.left_at IS NULL AND m.location_id = %d ORDER BY m.user_id', Db::table( 'org_members' ), Db::table( 'member_placements' ), $org_id, $unit_id ) );
	}

	public function insert( int $org_id, int $user_id, int $unit_id, Actor $actor ): int {
		if ( $org_id <= 0 || $user_id <= 0 || $unit_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit' ) );
		}
		Migrator::assert_placements_ready();
		Db::query( 'INSERT INTO %i (org_id, user_id, unit_id, open_slot, joined_at, added_by) VALUES (%d, %d, %d, 1, %s, %d)', Db::table( 'member_placements' ), $org_id, $user_id, $unit_id, Transaction::now(), max( 0, $actor->user_id ) );
		return Db::insert_id();
	}

	public function end_rows( array $ids, Actor $actor ): void {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return;
		}
		Migrator::assert_placements_ready();
		Db::query( 'UPDATE %i SET open_slot = NULL, left_at = %s, ended_by = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND open_slot = 1', array_merge( array( Db::table( 'member_placements' ), Transaction::now(), $actor->user_id ), $ids ) );
	}

	public function delete_for_org( int $org_id ): int {
		if ( $org_id <= 0 ) {
			throw new \LogicException( 'delete_for_org() needs an organisation ID > 0.' );
		}
		if ( ! Migrator::placements_ready() ) {
			return 0;
		}
		return Db::query( 'DELETE FROM %i WHERE org_id = %d', Db::table( 'member_placements' ), $org_id );
	}
}
