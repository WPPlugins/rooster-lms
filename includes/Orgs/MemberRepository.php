<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\Orgs\Registration\FieldDef;
use RoosterLMS\Orgs\Registration\FieldSet;
use RoosterLMS\Orgs\Registration\FieldValues;

defined( 'ABSPATH' ) || exit;

final class MemberRepository {

	public const MAX_PER_PAGE = 200;

	public const NAME_INDEX_MIN = 5000;

	public const NAME_INDEX = ' FORCE INDEX (by_org_name)';

	public const SORTS = array(
		'name'         => 'm.name_key',
		'email'        => 'u.user_email',
		'job_role'     => 'jr.position',
		'location'     => 'lo.position',
		'staff_status' => 'm.status',
		'active_until' => 'm.active_until',
	);

	private static ?int $whole_sort_max = null;

	private array $current = array();

	private array $org_settings = array();

	public function get( int $org_id, int $user_id ): ?Membership {
		$row = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $org_id, $user_id );
		return null === $row ? null : Membership::from_row( $row );
	}

	public function current_for_user( int $user_id ): ?Membership {
		$current = $this->current_for_users( array( $user_id ) )[ $user_id ] ?? array();
		if ( count( $current ) < 2 ) {
			return $current[0] ?? null;
		}
		$orgs = Services::org_repo()->get_many( array_map( static fn( Membership $m ): int => $m->org_id, $current ) );
		usort(
			$current,
			static function ( Membership $a, Membership $b ) use ( $orgs ): int {
				$a_active = isset( $orgs[ $a->org_id ] ) && OrgStatus::ACTIVE === $orgs[ $a->org_id ]->status;
				$b_active = isset( $orgs[ $b->org_id ] ) && OrgStatus::ACTIVE === $orgs[ $b->org_id ]->status;
				return array( $a_active ? 0 : 1, $a->joined_at, $a->org_id ) <=> array( $b_active ? 0 : 1, $b->joined_at, $b->org_id );
			}
		);
		return $current[0];
	}

	public function current_for_users( array $user_ids ): array {
		$user_ids = CourseRepository::ids( $user_ids );
		$miss     = array_values( array_diff( $user_ids, array_keys( $this->current ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->current[ $id ] = array();
			}
			$rows = Db::rows(

					'SELECT m.*, o.settings AS org_settings FROM %i m LEFT JOIN %i o ON o.id = m.org_id WHERE m.user_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') AND m.left_at IS NULL ORDER BY m.user_id, m.org_id',
					array_merge( array( Db::table( 'org_members' ), Db::table( 'orgs' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$m                                = Membership::from_row( $row );
				$this->current[ $m->user_id ][]   = $m;
				$this->org_settings[ $m->org_id ] = OrgSettings::from_json( isset( $row['org_settings'] ) ? (string) $row['org_settings'] : null );
			}
		}
		$out = array();
		foreach ( $user_ids as $id ) {
			$out[ $id ] = $this->current[ $id ];
		}
		return $out;
	}

	public function memberships_of( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		return array_values( $this->current_for_users( array( $user_id ) )[ $user_id ] ?? array() );
	}

	public function membership_in( int $org_id, int $user_id ): ?Membership {
		foreach ( $this->memberships_of( $user_id ) as $membership ) {
			if ( $membership->org_id === $org_id ) {
				return $membership;
			}
		}
		return null;
	}

	public function catalogue_org_ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$ids = array_map( static fn( Membership $m ): int => $m->org_id, $this->memberships_of( $user_id ) );
		$filtered = apply_filters( 'rooster_lms_catalogue_org_ids', $ids, $user_id );
		$out      = CourseRepository::ids( is_array( $filtered ) ? $filtered : $ids );
		sort( $out );
		return $out;
	}

	public function page( OrgScope $scope, int $org_id, MemberListQuery $q ): array {
		$scope->require_members( $org_id );
		global $wpdb;
		$per_page = max( 1, min( self::MAX_PER_PAGE, $q->per_page ) );
		$page     = max( 1, $q->page );
		$term     = Fold::fold( $q->search );
		$email    = '' !== trim( $q->search ) && str_contains( $q->search, '@' );
		$by_name  = ! isset( self::SORTS[ $q->orderby ] ) || 'name' === $q->orderby;
		$sort     = self::SORTS[ $q->orderby ] ?? self::SORTS['name'];
		$dir      = 'desc' === $q->order ? 'DESC' : 'ASC';
		$users = 'email' === $q->orderby || $email;
		$joins = SqlPart::of( '' );
		if ( $users ) {
			$joins = $joins->add( SqlPart::of( ' LEFT JOIN %i u ON u.ID = m.user_id', $wpdb->users ) );
		}
		$multi    = $scope->multi_unit( $org_id );
		$in_scope = $multi ? $scope->unit_scope( $org_id, OrgScope::MANAGE_MASK ) : null;
		if ( 'job_role' === $q->orderby ) {
			$joins = $joins->add( SqlPart::of( ' LEFT JOIN %i jr ON jr.id = m.job_role_id', Db::table( 'job_roles' ) ) );
		} elseif ( 'location' === $q->orderby && $multi ) {
			$joins = $joins->add( SqlPart::of( ' LEFT JOIN %i lo ON lo.id = ', Db::table( 'org_units' ) )->add( Services::placement_repo()->first_unit_sql( 'm', $in_scope ) ) );
		} elseif ( 'location' === $q->orderby ) {
			$joins = $joins->add( SqlPart::of( ' LEFT JOIN %i lo ON lo.id = m.location_id', Db::table( 'org_units' ) ) );
		}
		$where  = SqlPart::of( ' WHERE m.org_id = %d AND m.left_at IS NULL', $org_id );
		$units  = $q->unit_list();
		$branch = SqlPart::of( '' );
		if ( $multi ) {
			$branch = Branch::where( $scope, $org_id, 'm', OrgScope::MANAGE_MASK, array() === $units ? null : $units );
			$where = $where->add( $branch );
			if ( $q->has_extras ) {
				$where = $where->add( Services::placement_repo()->has_extras_where( 'm', $in_scope ) );
			}
		} else {
			$branch = $scope->unit_where( $org_id, 'm.location_id', OrgScope::MANAGE_MASK );
			$where = $where->add( $branch );
		}
		if ( $q->role_mask > 0 ) {
			$where = $where->add( SqlPart::of( ' AND ( m.roles & %d ) <> 0', $q->role_mask ) );
		}
		$where = $where->add( SqlPart::and_in( 'm.job_role_id', $q->job_role_list() ) );
		if ( array() !== $units && ! $multi ) {
			$sub     = OrgUnitRepository::subtree_where( 'm.location_id', $units );
			$where = $where->add( $sub );
			$branch = $branch->add( $sub );
		}
		$today = \RoosterLMS\Core\Clock::org_today( $org_id );
		$staff = $q->staff_list();
		if ( array() !== $staff ) {
			if ( array() !== array_diff( $staff, StaffStatus::ALL ) ) {
				\RoosterLMS\Domain\DomainError::raise( \RoosterLMS\Domain\ErrorCode::INVALID, array( 'reason' => 'staff_status' ) );
			}
			$where = $where->add( StaffStatus::where_any( 'm', $staff, $today ) );
		}
		if ( $email ) {
			$where = $where->add( SqlPart::of( ' AND u.user_email LIKE %s', '%' . $wpdb->esc_like( strtolower( trim( $q->search ) ) ) . '%' ) );
		} elseif ( '' !== $term ) {
			$where = $where->add( SqlPart::of( ' AND m.name_key LIKE %s', '% ' . $wpdb->esc_like( $term ) . '%' ) );
		}
		$regf       = $this->regf( $org_id, $q );
		$fsql       = $regf['filters'] ? FieldValues::where_sql( 'm', $org_id, $q->fields ) : SqlPart::of( '' );
		$where = $where->add( $fsql );
		$incomplete = $q->incomplete && null !== $regf['org'];
		$failing    = $incomplete ? self::failing_units( $regf['org'] ) : array();
		$bare_joins = $joins;
		$bare_where = $where;
		if ( $incomplete ) {
			list( $missing, $test ) = FieldValues::incomplete_parts( 'm', $regf['org'], $failing );
			$joins = $joins->add( $missing );
			$where = $where->add( $test );
		}
		$ride     = $regf['ride'] ? SqlPart::of( ', ' )->add( FieldValues::ride_sql( 'm' ) )->add( $regf['parked'] ? SqlPart::of( ', ' )->add( FieldValues::parked_sql( 'm' ) ) : SqlPart::of( '' ) ) : SqlPart::of( '' );
		$filtered = ! $fsql->is_empty() || $incomplete;
		$flagged = $q->flag_incomplete && ! $incomplete && null !== $regf['org'];
		$columns = $flagged ? $ride->add( SqlPart::of( ', ' )->add( FieldValues::incomplete_predicate( 'm', $regf['org'], self::failing_units( $regf['org'] ), FieldValues::INCOMPLETE_ROW )[1] )->add( ' AS rl_incomplete' ) ) : $ride;
		$count = SqlPart::of( 'FROM %i m', Db::table( 'org_members' ) )->add( $joins )->add( $where );
		$plain = $multi && ! $email && '' === $term && $q->role_mask <= 0 && array() === $q->job_role_list() && array() === $staff && ! $q->has_extras && ! $filtered;
		$other     = $email || array() !== $q->job_role_list() || array() !== $staff || $q->has_extras || ( $q->role_mask > 0 && 0 === ( $q->role_mask & MemberRole::LEARNER->value ) );
		$selective = $other || $incomplete;
		$hint      = '';
		$total     = $q->known_total;
		$drive     = null;
		$none      = false;
		if ( null !== $regf['sort'] ) {
			$by_name = false;
		} elseif ( $by_name && ! $selective && ! $fsql->is_empty() ) {
			$alone   = $branch->is_empty() && '' === $term && $q->role_mask <= 0 ? FieldValues::filter_count_sql( $org_id, $q->fields ) : null;
			$total ??= (int) Db::value( $alone ?? SqlPart::of( 'SELECT COUNT(*) ' )->add( $count ) );
			$size    = $this->branch_size( $scope, $org_id, $branch, $units );
			if ( $total * 50 >= $size ) {
				$hint = $branch->is_empty() || $size >= self::NAME_INDEX_MIN ? self::NAME_INDEX : '';
			} else {
				$drive = FieldValues::drive_sql( 'm', $org_id, $q->fields );
			}
		} elseif ( $by_name && $incomplete && ! $other && $fsql->is_empty() ) {
			if ( null === $total ) {
				list( , $test ) = FieldValues::incomplete_predicate( 'm', $regf['org'], $failing, FieldValues::INCOMPLETE_COUNT );
				$both  = Db::row( SqlPart::of( 'SELECT COUNT(*) AS n, COALESCE( SUM( ' )->add( $test )->add( ' ), 0 ) AS k ' )->add( SqlPart::of( 'FROM %i m', Db::table( 'org_members' ) ) )->add( $bare_joins )->add( $bare_where ) );
				$total = (int) ( $both['k'] ?? 0 );
				$size  = (int) ( $both['n'] ?? 0 );
			} else {
				$size = $this->branch_size( $scope, $org_id, $branch, $units );
			}
			$common = $total * 50 >= $size;
			$none   = 0 === $total;
			if ( ! $none && ( $branch->is_empty() || ( $common && $size >= self::NAME_INDEX_MIN ) ) ) {
				$hint = self::NAME_INDEX;
				if ( $common ) {
					list( $missing, $test ) = FieldValues::incomplete_predicate( 'm', $regf['org'], $failing, FieldValues::INCOMPLETE_WALK );
					$joins                  = $bare_joins->add( $missing );
					$where                  = $bare_where->add( SqlPart::of( ' AND ' )->add( $test ) );
				}
			}
		} elseif ( $by_name && ! $selective ) {
			if ( $branch->is_empty() ) {
				$hint = self::NAME_INDEX;
			} elseif ( $multi ) {
				$total ??= $plain ? $scope->member_count( $org_id, OrgScope::MANAGE_MASK, array() === $units ? null : $units ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $count ) );
				$hint    = $total >= self::NAME_INDEX_MIN ? self::NAME_INDEX : '';
			}
		}
		$order = $by_name ? 'm.name_key ' . $dir . ', m.user_id ' . $dir : $sort . ' ' . $dir . ', m.name_key ASC, m.user_id ASC';
		$sized = null;
		if ( $none ) {
			$rows = array();
		} elseif ( null !== $regf['sort'] ) {
			$rows = $this->field_sorted( $scope, $org_id, $branch, $units, $regf['sort'], $dir, $joins, $where, $columns, $per_page, $page, $sized );
		} elseif ( null !== $drive ) {
			$rows = Db::rows( SqlPart::of( 'SELECT m.*' )->add( $columns )->add( SqlPart::of( ' ' )->add( $drive[0] ) )->add( $joins )->add( $where )->add( $drive[1]->add( ' ORDER BY ' . $order ) )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) ) );
		} else {
			$rows = Db::rows( SqlPart::of( 'SELECT m.*' )->add( $columns )->add( ' ' )->add( SqlPart::of( 'FROM %i m', Db::table( 'org_members' ) ) )->add( $hint )->add( $joins )->add( $where )->add( ' ORDER BY ' . $order )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, ( $page - 1 ) * $per_page ) ) );
		}
		if ( null === $total ) {
			if ( 1 === $page && count( $rows ) < $per_page ) {
				$total = count( $rows );
			} elseif ( null !== $sized && ! $email && '' === $term && $q->role_mask <= 0 && array() === $q->job_role_list() && array() === $staff && ! $q->has_extras && ! $filtered ) {
				$total = $sized;
			} elseif ( $plain || ( $branch->is_empty() && ! $email && '' === $term && $q->role_mask <= 0 && array() === $q->job_role_list() && array() === $staff && ! $q->has_extras && ! $filtered ) ) {
				$total = $branch->is_empty() ? ( \RoosterLMS\Reports\UnitRollup::org_members( $org_id ) ?? (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $count ) ) ) : $scope->member_count( $org_id, OrgScope::MANAGE_MASK, array() === $units ? null : $units );
			} else {
				$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $count ) );
			}
		}
		$users = self::users( array_map( static fn( array $row ): int => (int) $row['user_id'], $rows ) );
		$placed = $multi && array() !== $rows ? Services::placement_repo()->for_members( $org_id, array_map( static fn( array $row ): int => (int) $row['user_id'], $rows ), $in_scope ) : array();
		$values = ! $ride->is_empty() ? FieldValues::from_rows( $org_id, $rows ) : array();
		$out    = array();
		foreach ( $rows as $row ) {
			$m     = Membership::from_row( $row );
			$user  = $users[ $m->user_id ] ?? null;
			$out[] = new MemberRow(
				$m,
				null === $user
					/* translators: %d: user ID. */
					? sprintf( __( 'Deleted user #%d', 'rooster-lms' ), $m->user_id )
					: $user['display_name'],
				null === $user ? '' : $user['user_email'],
				StaffStatus::effective( $m, $today ),
				$multi ? self::row_units( $placed[ $m->user_id ] ?? null ) : null,
				$multi ? ( $placed[ $m->user_id ]['covered'] ?? true ) : true,
				$values[ $m->user_id ] ?? array(),
				$regf['parked'] ? FieldValues::parse_parked( $row ) : array(),
				$incomplete ? true : ( $flagged ? 1 === (int) ( $row['rl_incomplete'] ?? 0 ) : null )
			);
		}
		return array(
			'rows'  => $out,
			'total' => $total,
		);
	}

	private function regf( int $org_id, MemberListQuery $q ): array {
		$out   = array(
			'org'     => null,
			'ride'    => false,
			'parked'  => false,
			'filters' => false,
			'sort'    => null,
		);
		$sorts = 1 === preg_match( '/^x([1-9][0-9]{0,4})$/', $q->orderby, $m );
		if ( ( ! $q->with_fields && array() === $q->fields && ! $q->incomplete && ! $q->flag_incomplete && ! $sorts ) || ! FieldValues::ready() ) {
			return $out;
		}
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			return $out;
		}
		$set            = FieldSet::for_settings( $org->settings );
		$out['org']     = $org;
		$out['ride']    = $q->with_fields && $set->has_fields();
		$out['parked']  = $out['ride'] && $set->has_unique();
		$out['filters'] = array() !== $q->fields && $set->has_fields();
		$def            = $sorts ? $set->field( (int) $m[1] ) : null;
		$out['sort']    = null !== $def && in_array( $def->kind, array( 'text', 'number', 'date' ), true ) ? $def : null;
		return $out;
	}

	private function branch_size( OrgScope $scope, int $org_id, SqlPart $branch, array $units ): int {
		if ( $branch->is_empty() ) {
			return \RoosterLMS\Reports\UnitRollup::org_members( $org_id ) ?? (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org_id );
		}
		return $scope->member_count( $org_id, OrgScope::MANAGE_MASK, array() === $units ? null : $units );
	}

	private function field_sorted( OrgScope $scope, int $org_id, SqlPart $branch, array $units, FieldDef $def, string $dir, SqlPart $joins, SqlPart $where, SqlPart $ride, int $per_page, int $page, ?int &$size = null ): array {
		global $wpdb;
		$offset = ( $page - 1 ) * $per_page;
		$table  = SqlPart::of( 'FROM %i m', Db::table( 'org_members' ) );
		$size   = $this->branch_size( $scope, $org_id, $branch, $units );
		if ( $size < ( self::$whole_sort_max ?? self::NAME_INDEX_MIN ) ) {
			$key = FieldValues::sort_key_sql( 'm', $def->id );
			return Db::rows( SqlPart::of( 'SELECT m.*' )->add( $ride )->add( ' ' )->add( $table )->add( $joins )->add( $where )->add( ' ORDER BY ' )->add( $key )->add( ' IS NULL, ' )->add( $key )->add( ' ' . $dir . ', m.name_key ASC, m.user_id ASC' )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, $offset ) ) );
		}
		list( $from, $held_where, $order ) = FieldValues::holders_sql( 'm', $org_id, $def->id, $dir );
		$rows                              = Db::rows( SqlPart::of( 'SELECT m.*' )->add( $ride )->add( SqlPart::of( ' ' )->add( $from ) )->add( $joins )->add( $where )->add( $held_where->add( ' ORDER BY ' . $order ) )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page, $offset ) ) );
		if ( count( $rows ) >= $per_page ) {
			return $rows;
		}
		$held  = array() !== $rows || 0 === $offset ? $offset + count( $rows ) : (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from )->add( $joins )->add( $where )->add( $held_where ) );
		list( $blank_join, $blank_test ) = FieldValues::blank_parts( 'm', $def->id );
		$blank                           = Db::rows( SqlPart::of( 'SELECT m.*' )->add( $ride )->add( ' ' )->add( $table )->add( self::NAME_INDEX )->add( $joins )->add( $blank_join )->add( $where )->add( $blank_test . ' ORDER BY m.name_key ASC, m.user_id ASC' )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $per_page - count( $rows ), max( 0, $offset - $held ) ) ) );
		return array_merge( $rows, $blank );
	}

	public static function field_sorted_rows( SqlPart $select, SqlPart $joins, SqlPart $where, int $org_id, FieldDef $def, string $dir, int $limit, int $offset ): array {
		global $wpdb;
		$dir                               = 'DESC' === strtoupper( $dir ) ? 'DESC' : 'ASC';
		$limit                             = max( 1, $limit );
		$offset                            = max( 0, $offset );
		$reach                             = SqlPart::of( ' LIMIT %d', $offset + $limit );
		list( $from, $held_where, $order ) = FieldValues::holders_sql( 'm', $org_id, $def->id, $dir );
		list( $blank_join, $blank_test )   = FieldValues::blank_parts( 'm', $def->id );
		$table                             = SqlPart::of( 'FROM %i m', Db::table( 'org_members' ) );
		$sql = SqlPart::of( '( SELECT ' )->add( $select )->add( SqlPart::of( ', 0 AS rl_phase, rlfs.vkey AS rl_sk, rlfs.user_id AS rl_su ' )->add( $from ) )->add( $joins )->add( $where )->add( $held_where->add( ' ORDER BY ' . $order ) )->add( $reach )->add( ' )' . " UNION ALL ( SELECT " )->add( $select )->add( ", 1 AS rl_phase, '' AS rl_sk, 0 AS rl_su " )->add( $table )->add( self::NAME_INDEX )->add( $joins )->add( $blank_join )->add( $where )->add( $blank_test . ' ORDER BY m.name_key ASC, m.user_id ASC' )->add( $reach )->add( ' )' . ' ORDER BY rl_phase ASC, rl_sk ' . $dir . ', rl_su ' . $dir . ', name_key ASC, user_id ASC' )->add( SqlPart::of( ' LIMIT %d OFFSET %d', $limit, $offset ) );
		return Db::rows( $sql );
	}

	public static function set_whole_sort_max( ?int $members ): void {
		self::$whole_sort_max = $members;
	}

	public static function failing_units( Org $org ): array {
		$set  = FieldSet::for_settings( $org->settings );
		$need = array();
		foreach ( $set->levels() as $def ) {
			if ( $def->required() && ! $def->above ) {
				$need[ $def->type_id ] = true;
			}
		}
		$out = $set->place_required() ? array( 0 => true ) : array();
		if ( array() === $need ) {
			return array_keys( $out );
		}
		$units = array();
		foreach ( Services::org_unit_repo()->for_org( $org->id ) as $unit ) {
			$units[ $unit->id ] = $unit;
		}
		$typed = $org->settings->type_mode();
		foreach ( $units as $unit ) {
			if ( $unit->depth <= 0 || ! isset( $need[ $typed ? $unit->type_id : $unit->depth ] ) ) {
				continue;
			}
			$out[0] = true;
			$parent = $units[ $unit->parent_id ] ?? null;
			while ( null !== $parent && ! isset( $out[ $parent->id ] ) ) {
				$out[ $parent->id ] = true;
				$parent             = $units[ $parent->parent_id ] ?? null;
			}
		}
		return array_keys( $out );
	}

	public function totals( int $org_id, ?OrgScope $scope = null, bool $learners = true ): array {
		global $wpdb;
		$viewer = get_current_user_id();
		$scope  = $scope ?? ( $viewer > 0 ? OrgScope::for_user( $viewer ) : null );
		if ( ! $learners ) {
			$members = null === $scope ? \RoosterLMS\Reports\UnitRollup::org_members( $org_id ) : $scope->member_count( $org_id, OrgScope::MANAGE_MASK );
			return array(
				'members'  => $members ?? (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL', Db::table( 'org_members' ), $org_id ),
				'learners' => 0,
			);
		}
		$where = null === $scope ? SqlPart::of( '' ) : Branch::where( $scope, $org_id, '', OrgScope::MANAGE_MASK );
		$row   = Db::row( SqlPart::of( 'SELECT COUNT(*) AS members, COALESCE(SUM(CASE WHEN ( roles & %d ) <> 0 THEN 1 ELSE 0 END), 0) AS learners FROM %i WHERE org_id = %d AND left_at IS NULL', MemberRole::LEARNER->value, Db::table( 'org_members' ), $org_id )->add( $where ) );
		return array(
			'members'  => (int) ( $row['members'] ?? 0 ),
			'learners' => (int) ( $row['learners'] ?? 0 ),
		);
	}

	public function counts_for_orgs( OrgScope $scope, array $org_ids ): array {
		$org_ids = CourseRepository::ids( $org_ids );
		$where   = array();
		$plain   = true;
		$multi   = false;
		foreach ( $org_ids as $org_id ) {
			$scope->require_members( $org_id );
			$where[ $org_id ] = Branch::where( $scope, $org_id, 'm', OrgScope::MANAGE_MASK );
			$plain            = $plain && $where[ $org_id ]->is_empty();
			$multi            = $multi || ( ! $where[ $org_id ]->is_empty() && $scope->multi_unit( $org_id ) );
		}
		if ( array() === $org_ids ) {
			return array();
		}
		global $wpdb;
		$out = array_fill_keys( $org_ids, 0 );
		if ( $plain ) {
			$sql = SqlPart::of(
				'SELECT org_id, COUNT(*) AS n FROM %i WHERE org_id IN (' . implode( ',', array_fill( 0, count( $org_ids ), '%d' ) ) . ') AND left_at IS NULL GROUP BY org_id',
				array_merge( array( Db::table( 'org_members' ) ), $org_ids )
			);
		} elseif ( $multi ) {
			$parts = array();
			$wide  = array_keys( array_filter( $where, static fn( SqlPart $predicate ): bool => $predicate->is_empty() ) );
			if ( array() !== $wide ) {
				$parts[] = SqlPart::of(
					'SELECT org_id, COUNT(*) AS n FROM %i WHERE org_id IN (' . implode( ',', array_fill( 0, count( $wide ), '%d' ) ) . ') AND left_at IS NULL GROUP BY org_id',
					array_merge( array( Db::table( 'org_members' ) ), $wide )
				);
			}
			foreach ( $where as $org_id => $predicate ) {
				if ( ! $predicate->is_empty() ) {
					$parts[] = SqlPart::of( 'SELECT %d AS org_id, COUNT(*) AS n FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL', $org_id, Db::table( 'org_members' ), $org_id )->add( $predicate );
				}
			}
			$sql = SqlPart::join( ' UNION ALL ', $parts );
		} else {
			$any = array();
			foreach ( $where as $org_id => $predicate ) {
				$any[] = SqlPart::of( '( m.org_id = %d', $org_id )->add( $predicate->add( ' )' ) );
			}
			$sql = SqlPart::of( 'SELECT m.org_id, COUNT(*) AS n FROM %i m WHERE m.left_at IS NULL AND ( ', Db::table( 'org_members' ) )->add( SqlPart::join( ' OR ', $any ) )->add( ' ) GROUP BY m.org_id' );
		}
		$rows = Db::rows( $sql );
		foreach ( $rows as $row ) {
			$out[ (int) $row['org_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	private static function row_units( ?array $placed ): array {
		$out = array();
		foreach ( $placed['units'] ?? array() as $unit ) {
			$out[] = array(
				'id'      => (int) $unit['unit'],
				'primary' => (bool) $unit['primary'],
			);
		}
		return $out;
	}

	public function forget( int $user_id ): void {
		unset( $this->current[ $user_id ] );
	}

	public function forget_all(): void {
		$this->current      = array();
		$this->org_settings = array();
	}

	public function org_settings_seen( int $org_id ): ?OrgSettings {
		return $this->org_settings[ $org_id ] ?? null;
	}

	public function shared_member_locked( int $org_id ): bool {
		return null !== Db::value(

				'SELECT 1 FROM %i m JOIN %i o ON o.user_id = m.user_id AND o.org_id <> m.org_id AND o.left_at IS NULL WHERE m.org_id = %d AND m.left_at IS NULL LIMIT 1 LOCK IN SHARE MODE',
				Db::table( 'org_members' ),
				Db::table( 'org_members' ),
				$org_id

		);
	}

	public function shared_member_count( int $org_id ): int {
		return (int) Db::value(

				'SELECT COUNT(DISTINCT m.user_id) FROM %i m JOIN %i o ON o.user_id = m.user_id AND o.org_id <> m.org_id AND o.left_at IS NULL WHERE m.org_id = %d AND m.left_at IS NULL',
				Db::table( 'org_members' ),
				Db::table( 'org_members' ),
				$org_id

		);
	}

	public function forget_org( int $org_id ): void {
		unset( $this->org_settings[ $org_id ] );
	}

	public function learners_with_roles( int $org_id, array $job_role_ids ): array {
		$job_role_ids = CourseRepository::ids( $job_role_ids );
		if ( $org_id <= 0 || array() === $job_role_ids ) {
			return array();
		}
		return array_map(
			'intval',
			Db::col(

					'SELECT user_id FROM %i WHERE job_role_id IN (' . implode( ',', array_fill( 0, count( $job_role_ids ), '%d' ) ) . ') AND org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0 ORDER BY user_id',
					array_merge( array( Db::table( 'org_members' ) ), $job_role_ids, array( $org_id, MemberRole::LEARNER->value ) )

			)
		);
	}

	public function learner_ids( int $org_id ): array {
		return array_map( 'intval', Db::col( 'SELECT user_id FROM %i WHERE org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0 ORDER BY user_id', Db::table( 'org_members' ), $org_id, MemberRole::LEARNER->value ) );
	}

	public static function users( array $user_ids ): array {
		$user_ids = CourseRepository::ids( $user_ids );
		if ( array() === $user_ids ) {
			return array();
		}
		global $wpdb;
		$rows = Db::rows(

				'SELECT ID, display_name, user_email FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $user_ids ), '%d' ) ) . ')',
				array_merge( array( $wpdb->users ), $user_ids )

		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['ID'] ] = array(
				'display_name' => (string) $row['display_name'],
				'user_email'   => (string) $row['user_email'],
			);
		}
		return $out;
	}
}
