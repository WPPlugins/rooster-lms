<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;

defined( 'ABSPATH' ) || exit;

final class OrgScope {

	public const UNIT_AWARE = true;

	public const MANAGE_MASK = 2;

	public const REPORT_MASK = 10;

	public const GRADE_MASK = 6;

	private const AUTHORITY = 14;

	private static array $memo = array();

	private static array $subtrees = array();

	private array $at = array();

	private static array $unit_facts = array();

	private function __construct(
		private readonly int $user_id,
		private readonly bool $site_wide,
		private readonly bool $all_reports,
		private readonly array $roles,
		private readonly array $reporting = array(),
		private readonly array $units = array(),
		private readonly array $member_units = array(),
		private readonly array $multi = array(),
		private readonly array $pending = array()
	) {}

	private static array $admitted = array();

	private static array $pending_managers = array();

	private static array $targets = array();

	private static array $placements = array();

	private static array $memberships = array();

	private const MULTI_UNIT = 1;

	private const MULTI_ORG = 2;

	public static function for_user( int $user_id ): self {
		if ( isset( self::$memo[ $user_id ] ) ) {
			return self::$memo[ $user_id ];
		}
		$user = Users::get( $user_id );
		if ( null === $user || ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) ) {
			self::$memo[ $user_id ] = new self( $user_id, false, false, array() );
			return self::$memo[ $user_id ];
		}
		$rows         = Db::rows(

				'SELECT 1 AS rl_kind, m.org_id, m.roles, COALESCE(m.location_id, 0) AS rl_unit, NULL AS starts_on, NULL AS ends_on, o.settings, o.timezone, NULL AS rl_chain
				FROM %i m JOIN %i o ON o.id = m.org_id AND o.status = %d
				WHERE m.user_id = %d AND m.left_at IS NULL
				UNION ALL
				SELECT 2 AS rl_kind, ra.org_id, ra.roles, ra.unit_id AS rl_unit, ra.starts_on, ra.ends_on, o.settings, o.timezone,
				( SELECT GROUP_CONCAT( p.ancestor_id ORDER BY p.depth DESC ) FROM %i p WHERE p.descendant_id = ra.unit_id ) AS rl_chain
				FROM %i ra JOIN %i o ON o.id = ra.org_id AND o.status = %d
				JOIN %i rm ON rm.org_id = ra.org_id AND rm.user_id = ra.user_id AND rm.left_at IS NULL
				JOIN %i u ON u.id = ra.unit_id AND u.org_id = ra.org_id AND u.state = %d
				WHERE ra.user_id = %d AND ra.open_slot = 1',
				Db::table( 'org_members' ),
				Db::table( 'orgs' ),
				OrgStatus::ACTIVE->value,
				$user_id,
				Db::table( 'org_unit_paths' ),
				Db::table( 'role_assignments' ),
				Db::table( 'orgs' ),
				OrgStatus::ACTIVE->value,
				Db::table( 'org_members' ),
				Db::table( 'org_units' ),
				OrgUnit::ACTIVE,
				$user_id

		);
		$roles        = array();
		$units        = array();
		$member_units = array();
		$reporting    = array();
		$days         = array();
		$facts        = array();
		$multi        = array();
		foreach ( $rows as $row ) {
			$org_id = (int) $row['org_id'];
			$bits   = (int) $row['roles'];
			if ( 1 === (int) $row['rl_kind'] ) {
				$roles[ $org_id ]        = $bits;
				$member_units[ $org_id ] = (int) $row['rl_unit'];
			} else {
				$chain = array_map( 'intval', explode( ',', (string) ( $row['rl_chain'] ?? '' ) ) );
				if ( (int) end( $chain ) === (int) $row['rl_unit'] ) {
					$facts[ (int) $row['rl_unit'] ] = array( $org_id, true, $chain );
				}
				$bits     = $bits & RoleAssignment::ROLES;
				$starts   = isset( $row['starts_on'] ) && '' !== (string) $row['starts_on'] ? (string) $row['starts_on'] : null;
				$ends     = isset( $row['ends_on'] ) && '' !== (string) $row['ends_on'] ? (string) $row['ends_on'] : null;
				$in_force = true;
				if ( null !== $starts || null !== $ends ) {
					$days[ $org_id ] = $days[ $org_id ] ?? InForce::day_in( (string) ( $row['timezone'] ?? '' ) );
					$in_force        = InForce::holds( $starts, $ends, $days[ $org_id ] );
				}
				if ( 0 === $bits || ! $in_force ) {
					continue;
				}
				$unit                      = (int) $row['rl_unit'];
				$units[ $org_id ][ $unit ] = ( $units[ $org_id ][ $unit ] ?? 0 ) | $bits;
			}
			$settings = isset( $row['settings'] ) ? (string) $row['settings'] : '';
			if ( ! isset( $multi[ $org_id ] ) && ( str_contains( $settings, '"multi_unit"' ) || str_contains( $settings, '"multi_org"' ) ) ) {
				$parsed           = OrgSettings::from_json( $settings );
				$multi[ $org_id ] = ( $parsed->multi_unit ? self::MULTI_UNIT : 0 ) | ( $parsed->multi_org ? self::MULTI_ORG : 0 );
			}
			if ( ! isset( $reporting[ $org_id ] ) && ( $bits & MemberRole::INSTRUCTOR->value ) !== 0 && str_contains( $settings, 'instructor_reports' ) && OrgSettings::from_json( $settings )->instructor_reports ) {
				$reporting[ $org_id ] = true;
			}
		}
		foreach ( array_keys( $units ) as $org_id ) {
			if ( ! isset( $roles[ $org_id ] ) ) {
				unset( $units[ $org_id ] );
				continue;
			}
			ksort( $units[ $org_id ] );
		}
		$scope                  = new self(
			$user_id,
			user_can( $user, 'rooster_lms_manage_orgs' ), // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			user_can( $user, 'rooster_lms_view_all_reports' ), // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster site capability (Core\Capabilities::SITE).
			$roles,
			$reporting,
			$units,
			$member_units,
			array_filter( $multi ),
			self::$admitted[ $user_id ] ?? array()
		);
		self::$unit_facts       = $facts + self::$unit_facts;
		self::$memo[ $user_id ] = $scope;
		return $scope;
	}

	public static function forget( ?int $user_id = null ): void {
		UnitAuthority::reset();
		if ( null === $user_id ) {
			self::$memo             = array();
			self::$unit_facts       = array();
			self::$subtrees         = array();
			self::$pending_managers = array();
			self::$targets          = array();
			self::$placements       = array();
			self::$memberships      = array();
			return;
		}
		unset( self::$memo[ $user_id ], self::$placements[ $user_id ], self::$memberships[ $user_id ] );
		foreach ( array_keys( self::$targets ) as $key ) {
			if ( str_ends_with( $key, ':' . $user_id ) ) {
				unset( self::$targets[ $key ] );
			}
		}
	}

	public static function admit_pending( int $user_id, int $org_id, callable $work ): mixed {
		if ( $user_id <= 0 || $org_id <= 0 || isset( self::$admitted[ $user_id ][ $org_id ] ) ) {
			return $work();
		}
		self::$admitted[ $user_id ][ $org_id ] = true;
		unset( self::$memo[ $user_id ] );
		try {
			return $work();
		} finally {
			unset( self::$admitted[ $user_id ][ $org_id ] );
			if ( array() === self::$admitted[ $user_id ] ) {
				unset( self::$admitted[ $user_id ] );
			}
			unset( self::$memo[ $user_id ] );
		}
	}

	public static function pending_admitted( int $org_id ): bool {
		foreach ( self::$admitted as $orgs ) {
			if ( isset( $orgs[ $org_id ] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function pending_manager( int $org_id, int $user_id ): bool {
		if ( $org_id <= 0 || $user_id <= 0 ) {
			return false;
		}
		$key = $org_id . ':' . $user_id;
		if ( ! isset( self::$pending_managers[ $key ] ) ) {
			$roles                          = Db::value( 'SELECT roles FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org_id, $user_id );
			self::$pending_managers[ $key ] = null !== $roles && ( (int) $roles & MemberRole::MANAGER->value ) !== 0;
		}
		return self::$pending_managers[ $key ];
	}

	public static function subtrees( array $unit_ids ): array {
		$ids = array();
		foreach ( $unit_ids as $id ) {
			if ( (int) $id > 0 ) {
				$ids[ (int) $id ] = (int) $id;
			}
		}
		if ( array() === $ids ) {
			return array();
		}
		sort( $ids );
		$key = implode( ',', $ids );
		if ( ! isset( self::$subtrees[ $key ] ) ) {
			$rows   = Db::rows(

					'SELECT DISTINCT s.descendant_id, p.ancestor_id, p.depth, u.org_id, u.state FROM %i s JOIN %i p ON p.descendant_id = s.descendant_id JOIN %i u ON u.id = s.descendant_id WHERE s.ancestor_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY s.descendant_id, p.depth DESC',
					array_merge( array( Db::table( 'org_unit_paths' ), Db::table( 'org_unit_paths' ), Db::table( 'org_units' ) ), $ids )

			);
			$chains = array();
			$meta   = array();
			foreach ( $rows as $row ) {
				$unit                            = (int) $row['descendant_id'];
				$chains[ $unit ][]               = (int) $row['ancestor_id'];
				$meta[ $unit ]                   = array( (int) $row['org_id'], OrgUnit::ACTIVE === (int) $row['state'] );
				self::$subtrees[ $key ][ $unit ] = true;
			}
			foreach ( $chains as $unit => $chain ) {
				if ( ! isset( self::$unit_facts[ $unit ] ) && end( $chain ) === $unit ) {
					self::$unit_facts[ $unit ] = array( $meta[ $unit ][0], $meta[ $unit ][1], $chain );
				}
			}
			self::$subtrees[ $key ] = self::$subtrees[ $key ] ?? array();
		}
		return self::$subtrees[ $key ];
	}

	public function chain( int $unit_id ): array {
		return $unit_id > 0 ? $this->facts( $unit_id )[2] : array();
	}

	public function user_id(): int {
		return $this->user_id;
	}

	public function is_site_wide(): bool {
		return $this->site_wide;
	}

	public function can_view_all_reports(): bool {
		return $this->all_reports;
	}

	public function roles_in( int $org_id ): int {
		return ( $this->roles[ $org_id ] ?? 0 ) | ( isset( $this->pending[ $org_id ] ) ? MemberRole::MANAGER->value : 0 );
	}

	public function can_manage( int $org_id ): bool {
		return $this->site_wide || ( $org_id > 0 && ( $this->roles_in( $org_id ) & MemberRole::MANAGER->value ) !== 0 );
	}

	public function can_view_reports( int $org_id ): bool {
		return $this->can_manage( $org_id ) || $this->all_reports
			|| ( $org_id > 0 && ( $this->roles_in( $org_id ) & MemberRole::REPORTER->value ) !== 0 )
			|| $this->instructor_reports( $org_id )
			|| array() !== $this->unit_scope( $org_id, self::REPORT_MASK );
	}

	public function instructor_reports( int $org_id ): bool {
		return $org_id > 0 && isset( $this->reporting[ $org_id ] ) && ( $this->roles_in( $org_id ) & MemberRole::INSTRUCTOR->value ) !== 0;
	}

	public function can_grade( int $org_id ): bool {
		return $this->site_wide || ( $org_id > 0 && ( $this->roles_in( $org_id ) & self::GRADE_MASK ) !== 0 ) || $this->has_unit_bits( $org_id, self::GRADE_MASK );
	}

	public function org_ids( int $role_mask ): array {
		$out = array();
		foreach ( $this->roles as $org_id => $roles ) {
			if ( ( $roles & $role_mask ) !== 0 ) {
				$out[] = $org_id;
			}
		}
		sort( $out );
		return $out;
	}

	public function require_manage( int $org_id ): void {
		if ( ! $this->can_manage( $org_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function require_reports( int $org_id ): void {
		if ( ! $this->can_view_reports( $org_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function unit_roles( int $org_id ): array {
		return $this->units[ $org_id ] ?? array();
	}

	public function member_unit( int $org_id ): int {
		return $this->member_units[ $org_id ] ?? 0;
	}

	public function has_authority( int $org_id, int $mask ): bool {
		return ( $this->roles_in( $org_id ) & $mask ) !== 0 || $this->has_unit_bits( $org_id, $mask );
	}

	public function can_manage_members( int $org_id ): bool {
		return $this->can_manage( $org_id ) || $this->has_unit_bits( $org_id, self::MANAGE_MASK );
	}

	public function unit_scope( int $org_id, int $mask ): ?array {
		if ( $this->site_wide ) {
			return ApparentRoot::narrow( $org_id, null, true );
		}
		if ( $org_id <= 0 ) {
			return array();
		}
		if ( ( $this->roles_in( $org_id ) & $mask ) !== 0 ) {
			return ApparentRoot::narrow( $org_id, null, false );
		}
		$reports = ( $mask & MemberRole::REPORTER->value ) !== 0;
		if ( $reports && ( $this->all_reports || $this->instructor_reports( $org_id ) ) ) {
			return ApparentRoot::narrow( $org_id, null, false );
		}
		$out = array();
		foreach ( $this->unit_roles( $org_id ) as $unit_id => $bits ) {
			if ( ( $bits & $mask ) !== 0 || ( $reports && ( $bits & MemberRole::INSTRUCTOR->value ) !== 0 && isset( $this->reporting[ $org_id ] ) ) ) {
				$out[] = (int) $unit_id;
			}
		}
		return ApparentRoot::narrow( $org_id, $out, false );
	}

	public function unit_where( int $org_id, string $column, int $mask ): SqlPart {
		return OrgUnitRepository::subtree_where( $column, $this->unit_scope( $org_id, $mask ) );
	}

	public function multi_unit( int $org_id ): bool {
		return $this->multi_bit( $org_id, self::MULTI_UNIT );
	}

	public function multi_org( int $org_id ): bool {
		return $this->multi_bit( $org_id, self::MULTI_ORG );
	}

	public function multi_org_ids(): array {
		$out = array();
		foreach ( $this->multi as $org_id => $bits ) {
			if ( ( $bits & self::MULTI_ORG ) !== 0 && isset( $this->roles[ $org_id ] ) ) {
				$out[] = (int) $org_id;
			}
		}
		sort( $out );
		return $out;
	}

	private function multi_bit( int $org_id, int $bit ): bool {
		if ( $org_id <= 0 ) {
			return false;
		}
		if ( isset( $this->roles[ $org_id ] ) ) {
			return ( ( $this->multi[ $org_id ] ?? 0 ) & $bit ) !== 0;
		}
		if ( ! $this->site_wide && ! $this->all_reports ) {
			return false;
		}
		$settings = Services::org_repo()->get( $org_id )?->settings;
		return null !== $settings && ( self::MULTI_UNIT === $bit ? $settings->multi_unit : $settings->multi_org );
	}

	public function member_where( int $org_id, string $alias, int $mask, ?array $filter = null ): SqlPart {
		$column = '' === $alias ? 'location_id' : $alias . '.location_id';
		$scope  = $this->unit_scope( $org_id, $mask );
		if ( null === $scope && null === $filter ) {
			return SqlPart::of( '' );
		}
		if ( ! $this->multi_unit( $org_id ) ) {
			return $this->unit_where( $org_id, $column, $mask )->add( OrgUnitRepository::subtree_where( $column, $filter ) );
		}
		return self::placed_where( $org_id, $alias, $scope, $filter );
	}

	public static function placed_where( int $org_id, string $alias, ?array $scope, ?array $filter = null ): SqlPart {
		if ( null === $scope && null === $filter ) {
			return SqlPart::of( '' );
		}
		$scope  = null === $scope ? null : \RoosterLMS\Content\CourseRepository::ids( $scope );
		$filter = null === $filter ? null : \RoosterLMS\Content\CourseRepository::ids( $filter );
		if ( array() === $scope || array() === $filter ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		global $wpdb;
		$m       = PlacementRepository::member_ref( $alias );
		$paths   = Db::table( 'org_unit_paths' );
		$in      = static fn( array $ids ): string => implode( ',', array_map( 'intval', $ids ) );
		$primary = array();
		$joins = SqlPart::of( '' );
		$column = $m . '.location_id';
		if ( null !== $scope ) {
			$primary[] = SqlPart::of( 'EXISTS ( SELECT 1 FROM %i rlpa WHERE rlpa.descendant_id = ', $paths )->add( $column . ' AND rlpa.ancestor_id IN (' . $in( $scope ) . ') )' );
			$joins = $joins->add( SqlPart::of( ' JOIN %i rlpa ON rlpa.descendant_id = rlpx.unit_id AND rlpa.ancestor_id IN (', $paths )->add( $in( $scope ) . ')' ) );
		}
		if ( null !== $filter ) {
			$primary[] = SqlPart::of( 'EXISTS ( SELECT 1 FROM %i rlpf WHERE rlpf.descendant_id = ', $paths )->add( $column . ' AND rlpf.ancestor_id IN (' . $in( $filter ) . ') )' );
			$joins = $joins->add( SqlPart::of( ' JOIN %i rlpf ON rlpf.descendant_id = rlpx.unit_id AND rlpf.ancestor_id IN (', $paths )->add( $in( $filter ) . ')' ) );
		}
		return SqlPart::of( ' AND ( ( ' )->add( SqlPart::join( ' AND ', $primary ) )->add( ' )' )->add( SqlPart::of( ' OR EXISTS ( SELECT 1 FROM %i rlpx', Db::table( 'member_placements' ) ) )->add( $joins )->add( SqlPart::of( ' WHERE rlpx.org_id = %d AND rlpx.org_id = ', $org_id ) )->add( $m . '.org_id AND rlpx.user_id = ' . $m . '.user_id AND rlpx.open_slot = 1 ) )' );
	}

	public static function target( int $org_id, int $user_id ): array {
		$none = array(
			'member' => false,
			'roles'  => 0,
			'unit'   => 0,
			'units'  => array(),
			'extras' => array(),
		);
		if ( $org_id <= 0 || $user_id <= 0 ) {
			return $none;
		}
		$key = $org_id . ':' . $user_id;
		if ( isset( self::$targets[ $key ] ) ) {
			return self::$targets[ $key ];
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) {
			self::$targets[ $key ] = $none;
			return $none;
		}
		$rows  = Db::rows(

				'SELECT 1 AS rl_kind, m.roles, COALESCE(m.location_id, 0) AS rl_unit, NULL AS starts_on, NULL AS ends_on, o.timezone, o.settings, NULL AS rl_chain
				FROM %i m JOIN %i o ON o.id = m.org_id AND o.status = %d
				WHERE m.org_id = %d AND m.user_id = %d AND m.left_at IS NULL
				UNION ALL
				SELECT 2 AS rl_kind, ra.roles, ra.unit_id AS rl_unit, ra.starts_on, ra.ends_on, NULL, NULL,
				( SELECT GROUP_CONCAT( p.ancestor_id ORDER BY p.depth DESC ) FROM %i p WHERE p.descendant_id = ra.unit_id ) AS rl_chain
				FROM %i ra JOIN %i u ON u.id = ra.unit_id AND u.org_id = ra.org_id AND u.state = %d
				WHERE ra.org_id = %d AND ra.user_id = %d AND ra.open_slot = 1
				UNION ALL
				SELECT 3 AS rl_kind, 0, x.unit_id, NULL, NULL, NULL, NULL, NULL
				FROM %i x WHERE x.org_id = %d AND x.user_id = %d AND x.open_slot = 1',
				Db::table( 'org_members' ),
				Db::table( 'orgs' ),
				OrgStatus::ACTIVE->value,
				$org_id,
				$user_id,
				Db::table( 'org_unit_paths' ),
				Db::table( 'role_assignments' ),
				Db::table( 'org_units' ),
				OrgUnit::ACTIVE,
				$org_id,
				$user_id,
				Db::table( 'member_placements' ),
				$org_id,
				$user_id

		);
		$facts = $none;
		$day   = '';
		$multi = false;
		$later = array();
		foreach ( $rows as $row ) {
			if ( 1 === (int) $row['rl_kind'] ) {
				$facts['member'] = true;
				$facts['roles']  = (int) $row['roles'];
				$facts['unit']   = (int) $row['rl_unit'];
				$day             = InForce::day_in( (string) ( $row['timezone'] ?? '' ) );
				$settings        = (string) ( $row['settings'] ?? '' );
				$multi           = str_contains( $settings, '"multi_unit"' ) && OrgSettings::from_json( $settings )->multi_unit;
			} else {
				$later[] = $row;
			}
		}
		if ( ! $facts['member'] ) {
			self::$targets[ $key ] = $none;
			return $none;
		}
		foreach ( $later as $row ) {
			$unit = (int) $row['rl_unit'];
			if ( 3 === (int) $row['rl_kind'] ) {
				if ( $multi && $unit > 0 && $unit !== $facts['unit'] && ! in_array( $unit, $facts['extras'], true ) ) {
					$facts['extras'][] = $unit;
				}
				continue;
			}
			$chain = array_map( 'intval', explode( ',', (string) ( $row['rl_chain'] ?? '' ) ) );
			if ( (int) end( $chain ) === $unit && ! isset( self::$unit_facts[ $unit ] ) ) {
				self::$unit_facts[ $unit ] = array( $org_id, true, $chain );
			}
			$bits = (int) $row['roles'] & RoleAssignment::ROLES;
			if ( 0 !== $bits && InForce::holds( isset( $row['starts_on'] ) ? (string) $row['starts_on'] : null, isset( $row['ends_on'] ) ? (string) $row['ends_on'] : null, $day ) ) {
				$facts['units'][ $unit ] = ( $facts['units'][ $unit ] ?? 0 ) | $bits;
			}
		}
		ksort( $facts['units'] );
		sort( $facts['extras'] );
		self::$targets[ $key ] = $facts;
		return $facts;
	}

	public static function placements_of( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( isset( self::$placements[ $user_id ] ) ) {
			return self::$placements[ $user_id ];
		}
		$rows  = Db::rows(

				'SELECT 1 AS rl_kind, m.org_id, COALESCE(m.location_id, 0) AS rl_unit, o.settings, 0 AS rl_order, o.status AS rl_status
				FROM %i m JOIN %i o ON o.id = m.org_id AND o.status <> %d
				WHERE m.user_id = %d AND m.left_at IS NULL
				UNION ALL
				SELECT 2 AS rl_kind, x.org_id, x.unit_id, NULL, x.id, NULL FROM %i x WHERE x.user_id = %d AND x.open_slot = 1
				ORDER BY rl_kind, org_id, rl_order',
				Db::table( 'org_members' ),
				Db::table( 'orgs' ),
				OrgStatus::DELETED->value,
				$user_id,
				Db::table( 'member_placements' ),
				$user_id

		);
		$out   = array();
		$all   = array();
		$multi = array();
		foreach ( $rows as $row ) {
			$org  = (int) $row['org_id'];
			$unit = (int) $row['rl_unit'];
			if ( 1 === (int) $row['rl_kind'] ) {
				$all[] = $org;
				if ( OrgStatus::ACTIVE->value !== (int) $row['rl_status'] ) {
					continue;
				}
				$settings      = (string) ( $row['settings'] ?? '' );
				$out[ $org ]   = array( $unit );
				$multi[ $org ] = str_contains( $settings, '"multi_unit"' ) && OrgSettings::from_json( $settings )->multi_unit;
			} elseif ( isset( $out[ $org ] ) && $multi[ $org ] && $unit > 0 && ! in_array( $unit, $out[ $org ], true ) ) {
				$out[ $org ][] = $unit;
			}
		}
		ksort( $out );
		sort( $all );
		self::$placements[ $user_id ]  = $out;
		self::$memberships[ $user_id ] = array_values( array_unique( $all ) );
		return $out;
	}

	public static function membership_orgs_of( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		if ( ! isset( self::$memberships[ $user_id ] ) ) {
			self::placements_of( $user_id );
		}
		return self::$memberships[ $user_id ] ?? array();
	}

	public function member_source( int $org_id, int $mask, ?array $filter = null ): ?SqlPart {
		$scope = $this->unit_scope( $org_id, $mask );
		if ( null === $scope && null === $filter ) {
			return null;
		}
		return self::source_sql( $org_id, $scope, $filter, $this->multi_unit( $org_id ) );
	}

	public static function source_sql( int $org_id, ?array $scope, ?array $filter, bool $multi_unit ): SqlPart {
		global $wpdb;
		$scope  = null === $scope ? null : \RoosterLMS\Content\CourseRepository::ids( $scope );
		$filter = null === $filter ? null : \RoosterLMS\Content\CourseRepository::ids( $filter );
		if ( array() === $scope || array() === $filter ) {
			return SqlPart::of( ' (SELECT 0 AS user_id FROM DUAL WHERE 1 = 0) rls' );
		}
		if ( null === $scope && null === $filter ) {
			return SqlPart::of( ' (SELECT rlms_a.user_id FROM %i rlms_a WHERE rlms_a.org_id = %d AND rlms_a.left_at IS NULL) rls', Db::table( 'org_members' ), $org_id );
		}
		if ( null === $scope ) {
			$scope  = $filter;
			$filter = null;
		}
		$in    = static fn( array $ids ): string => implode( ',', array_map( 'intval', $ids ) );
		$paths = Db::table( 'org_unit_paths' );
		$by    = static fn( string $p ): SqlPart => null === $filter ? SqlPart::of( '' ) : SqlPart::of( ' JOIN %i ', $paths )->add( $p . 'f ON ' . $p . 'f.descendant_id = ' . $p . '.descendant_id AND ' . $p . 'f.ancestor_id IN (' . $in( $filter ) . ')' );
		$distinct = ! $multi_unit && ( count( $scope ) > 1 || ( null !== $filter && count( $filter ) > 1 ) ) ? 'DISTINCT ' : '';
		$sql      = SqlPart::of( '(SELECT ' . $distinct . 'rlms_m.user_id' )->add( SqlPart::of( ' FROM %i rlms_p', $paths ) )->add( $by( 'rlms_p' ) )->add( SqlPart::of( ' JOIN %i rlms_m ON rlms_m.org_id = %d AND rlms_m.left_at IS NULL AND rlms_m.location_id = rlms_p.descendant_id', Db::table( 'org_members' ), $org_id ) )->add( ' WHERE rlms_p.ancestor_id IN (' . $in( $scope ) . ')' );
		if ( $multi_unit ) {
			$sql = $sql->add( SqlPart::of( ' UNION SELECT rlms_x.user_id FROM %i rlms_q', $paths )->add( $by( 'rlms_q' ) )->add( SqlPart::of( ' JOIN %i rlms_x ON rlms_x.unit_id = rlms_q.descendant_id AND rlms_x.open_slot = 1 AND rlms_x.org_id = %d JOIN %i rlms_y ON rlms_y.org_id = rlms_x.org_id AND rlms_y.user_id = rlms_x.user_id AND rlms_y.left_at IS NULL', Db::table( 'member_placements' ), $org_id, Db::table( 'org_members' ) ) )->add( ' WHERE rlms_q.ancestor_id IN (' . $in( $scope ) . ')' ) );
		}
		return SqlPart::of( ' ' )->add( $sql )->add( ') rls' );
	}

	public function member_ids( int $org_id, int $mask, ?array $filter = null ): array {
		$source = $this->member_source( $org_id, $mask, $filter ) ?? self::source_sql( $org_id, null, null, false );
		return array_map( 'intval', Db::col( SqlPart::of( 'SELECT rls.user_id FROM' )->add( $source )->add( ' ORDER BY rls.user_id' ) ) );
	}

	public function member_count( int $org_id, int $mask, ?array $filter = null ): int {
		if ( null === $filter ) {
			$scope  = $this->unit_scope( $org_id, $mask );
			$stored = null === $scope
				? \RoosterLMS\Reports\UnitRollup::org_members( $org_id )
				: \RoosterLMS\Reports\UnitRollup::members( $org_id, $scope, $this->multi_unit( $org_id ) );
			if ( null !== $stored ) {
				return $stored;
			}
		}
		$source = $this->member_source( $org_id, $mask, $filter );
		if ( null === $source ) {
			return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org_id );
		}
		return (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM' )->add( $source ) );
	}

	public function roles_at( int $org_id, int $unit_id ): int {
		return $this->roles_in( $org_id ) | $this->assigned_at( $org_id, $unit_id )[0];
	}

	public function roles_above( int $org_id, int $unit_id ): int {
		return $this->roles_in( $org_id ) | $this->assigned_at( $org_id, $unit_id )[1];
	}

	public function can_manage_unit( int $org_id, int $unit_id ): bool {
		if ( ! $this->unit_of( $org_id, $unit_id ) ) {
			return false;
		}
		return $this->site_wide || ( $this->roles_at( $org_id, $unit_id ) & MemberRole::MANAGER->value ) !== 0;
	}

	public function can_delete_below( int $org_id, int $parent_id ): bool {
		if ( $org_id <= 0 || $parent_id <= 0 ) {
			return false;
		}
		return $this->site_wide || ( $this->roles_at( $org_id, $parent_id ) & MemberRole::MANAGER->value ) !== 0;
	}

	public function can_view_unit_reports( int $org_id, int $unit_id ): bool {
		if ( ! $this->unit_of( $org_id, $unit_id ) ) {
			return false;
		}
		if ( null === $this->unit_scope( $org_id, self::REPORT_MASK ) ) {
			return true;
		}
		$at = $this->assigned_at( $org_id, $unit_id )[0];
		return ( $at & self::REPORT_MASK ) !== 0 || ( ( $at & MemberRole::INSTRUCTOR->value ) !== 0 && isset( $this->reporting[ $org_id ] ) );
	}

	public function can_grade_unit( int $org_id, int $unit_id ): bool {
		if ( ! $this->unit_of( $org_id, $unit_id ) ) {
			return false;
		}
		return $this->site_wide || ( $this->roles_at( $org_id, $unit_id ) & self::GRADE_MASK ) !== 0;
	}

	public function require_members( int $org_id ): void {
		if ( ! $this->can_manage_members( $org_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function require_manage_unit( int $org_id, int $unit_id ): void {
		if ( ! $this->can_manage_unit( $org_id, $unit_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function scoped_org_ids( int $mask ): array {
		$out = array();
		foreach ( array_keys( $this->roles ) as $org_id ) {
			if ( $this->has_authority( $org_id, $mask ) ) {
				$out[] = (int) $org_id;
			}
		}
		sort( $out );
		return $out;
	}

	public function outranks( int $org_id, int $target_roles, array $target_units ): bool {
		if ( $this->site_wide ) {
			return true;
		}
		if ( $this->can_manage( $org_id ) ) {
			return ( $target_roles & MemberRole::MANAGER->value ) === 0;
		}
		if ( ( $target_roles & self::AUTHORITY ) !== 0 ) {
			return false;
		}
		foreach ( $target_units as $unit_id => $bits ) {
			$over = ( $bits & MemberRole::MANAGER->value ) !== 0 ? $this->roles_above( $org_id, (int) $unit_id ) : $this->roles_at( $org_id, (int) $unit_id );
			if ( ( $over & MemberRole::MANAGER->value ) === 0 ) {
				return false;
			}
		}
		return true;
	}

	public function fingerprint( int $org_id ): string {
		$facts = array( $this->site_wide, $this->all_reports );
		if ( $org_id > 0 ) {
			$facts[] = $this->roles_in( $org_id );
			$facts[] = isset( $this->reporting[ $org_id ] );
			$facts[] = $this->unit_roles( $org_id );
		}
		return substr( hash( 'sha256', (string) wp_json_encode( $facts ) ), 0, 16 );
	}

	private function has_unit_bits( int $org_id, int $mask ): bool {
		foreach ( $this->unit_roles( $org_id ) as $bits ) {
			if ( ( $bits & $mask ) !== 0 ) {
				return true;
			}
		}
		return false;
	}

	private function assigned_at( int $org_id, int $unit_id ): array {
		$assigned = $this->unit_roles( $org_id );
		if ( $unit_id <= 0 || array() === $assigned ) {
			return array( 0, 0 );
		}
		$key = $org_id . ':' . $unit_id;
		if ( ! isset( $this->at[ $key ] ) ) {
			$at    = 0;
			$above = 0;
			$facts = $this->facts( $unit_id );
			foreach ( $facts[0] === $org_id ? $facts[2] : array() as $ancestor ) {
				$bits = $assigned[ $ancestor ] ?? 0;
				$at  |= $bits;
				if ( $ancestor !== $unit_id ) {
					$above |= $bits;
				}
			}
			$this->at[ $key ] = array( $at, $above );
		}
		return $this->at[ $key ];
	}

	public function unit_active_in( int $org_id, int $unit_id ): bool {
		return $this->unit_of( $org_id, $unit_id );
	}

	private function unit_of( int $org_id, int $unit_id ): bool {
		if ( $org_id <= 0 || $unit_id <= 0 ) {
			return false;
		}
		if ( array() !== $this->unit_roles( $org_id ) ) {
			$facts = $this->facts( $unit_id );
			return $facts[0] === $org_id && $facts[1];
		}
		$unit = Services::org_unit_repo()->get( $unit_id );
		return null !== $unit && $unit->org_id === $org_id && $unit->is_active();
	}

	private function facts( int $unit_id ): array {
		if ( ! isset( self::$unit_facts[ $unit_id ] ) ) {
			$this->read_units( array( $unit_id ) );
		}
		return self::$unit_facts[ $unit_id ];
	}

	public function prime_units( array $unit_ids ): void {
		if ( array() === $this->units ) {
			return;
		}
		$this->read_units( $unit_ids );
	}

	private function read_units( array $unit_ids ): void {
		$miss = array();
		foreach ( $unit_ids as $unit_id ) {
			$unit_id = (int) $unit_id;
			if ( $unit_id > 0 && ! isset( self::$unit_facts[ $unit_id ] ) ) {
				$miss[ $unit_id ] = $unit_id;
			}
		}
		if ( array() === $miss ) {
			return;
		}
		$rows   = Db::rows(

				'SELECT p.descendant_id, p.ancestor_id, u.org_id, u.state FROM %i p JOIN %i u ON u.id = p.descendant_id WHERE p.descendant_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') ORDER BY p.descendant_id, p.depth DESC',
				array_merge( array( Db::table( 'org_unit_paths' ), Db::table( 'org_units' ) ), array_values( $miss ) )

		);
		$chains = array();
		$meta   = array();
		foreach ( $rows as $row ) {
			$unit              = (int) $row['descendant_id'];
			$chains[ $unit ][] = (int) $row['ancestor_id'];
			$meta[ $unit ]     = array( (int) $row['org_id'], OrgUnit::ACTIVE === (int) $row['state'] );
		}
		foreach ( $miss as $unit_id ) {
			$chain = $chains[ $unit_id ] ?? array();
			self::$unit_facts[ $unit_id ] = array() !== $chain && end( $chain ) === $unit_id ? array( $meta[ $unit_id ][0], $meta[ $unit_id ][1], $chain ) : array( 0, false, array() );
		}
	}
}
