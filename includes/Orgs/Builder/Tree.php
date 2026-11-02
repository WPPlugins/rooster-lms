<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Admin\Home\Prefs;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\ApparentRoot;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\InForce;
use RoosterLMS\Orgs\CohortKind;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\ManagerTitles;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\Offering;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Orgs\UnitType;
use RoosterLMS\Orgs\UnitTypes;
use RoosterLMS\Rest\UnitsController;
use RoosterLMS\UI\Looks;

defined( 'ABSPATH' ) || exit;

final class Tree {

	public const PREFS_KEY = 'builder';

	public static function rows( int $org_id, bool $locked = false ): array {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT id, org_id, parent_id, depth, position, name, address, seat_limit, state, type_id, updated_at FROM %i WHERE org_id = %d ORDER BY depth, position, id', Db::table( 'org_units' ), $org_id );
		$out = array();
		foreach ( Db::rows( $sql->add( ( $locked ? ' LOCK IN SHARE MODE' : '' ) ) ) as $row ) {
			$id         = (int) $row['id'];
			$out[ $id ] = array(
				'id'         => $id,
				'org_id'     => (int) $row['org_id'],
				'parent_id'  => (int) $row['parent_id'],
				'depth'      => (int) $row['depth'],
				'position'   => (int) $row['position'],
				'name'       => (string) $row['name'],
				'address'    => (string) $row['address'],
				'seat_limit' => null === $row['seat_limit'] ? null : (int) $row['seat_limit'],
				'state'      => (int) $row['state'],
				'type_id'    => (int) ( $row['type_id'] ?? 0 ),
				'updated_at' => (string) ( $row['updated_at'] ?? '' ),
			);
		}
		return $out;
	}

	public static function fingerprint( int $org_id, bool $locked = false, string $day = '' ): array {
		global $wpdb;
		$day  = '' !== $day ? $day : InForce::day( $org_id );
		$lock = $locked ? ' LOCK IN SHARE MODE' : '';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $lock is a constant locking clause, hash_sql() and the value list are constant SQL, InForce::join() / sql() are parts with their values.
		$sql = SqlPart::of( 'SELECT COALESCE(MAX(ra.id), 0) AS m, COUNT(*) AS n, COALESCE(BIT_XOR(' )->add( self::hash_sql( SqlPart::of( "ra.id, ra.user_id, ra.unit_id, ra.roles, IFNULL(ra.starts_on, ''), IFNULL(ra.ends_on, ''), ( 1" )->add( InForce::sql( 'ra', $day ) )->add( ' )' ) ) )->add( '), 0) AS x, ( SELECT COALESCE(BIT_XOR(' )->add( self::hash_sql( 'w.user_id, w.roles' ) )->add( '), 0) FROM %i w WHERE w.org_id = %d AND w.left_at IS NULL AND w.roles IN (' . MemberRole::values_sql( MemberRole::MANAGER->value ) . ')' . $lock . ' ) AS y FROM %i ra', Db::table( 'org_members' ), $org_id, Db::table( 'role_assignments' ) )->add( InForce::join( 'ra' ) )->add( SqlPart::of( ' WHERE ra.org_id = %d AND ra.open_slot = 1', $org_id ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		$row = Db::row( $sql->add( $lock ) );
		return array( (int) ( $row['m'] ?? 0 ), (int) ( $row['n'] ?? 0 ), (int) ( $row['x'] ?? 0 ), (int) ( $row['y'] ?? 0 ) );
	}

	private static function hash_sql( string|SqlPart $columns ): SqlPart {
		return SqlPart::of( "CAST(CONV(LEFT(MD5(CONCAT_WS(':', " )->add( $columns )->add( ')), 15), 16, 10) AS UNSIGNED)' );
	}

	private static function hash60( array $parts ): int {
		return (int) hexdec( substr( md5( implode( ':', $parts ) ), 0, 15 ) );
	}

	private static function assignment_hash( array $row, string $day ): int {
		$starts = null === $row['starts_on'] ? '' : (string) $row['starts_on'];
		$ends   = null === $row['ends_on'] ? '' : (string) $row['ends_on'];
		return self::hash60( array( (int) $row['id'], (int) $row['user_id'], (int) $row['unit_id'], (int) $row['roles'], $starts, $ends, InForce::holds( $starts, $ends, $day ) ? 1 : 0 ) );
	}

	public static function people( int $org_id, bool $courses = false, string $day = '' ): array {
		global $wpdb;
		$day = '' !== $day ? $day : InForce::day( $org_id );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the value list is constant integers; InForce::join() is a part with its values.
		$sql = SqlPart::of( 'SELECT 1 AS rl_kind, m.user_id, m.roles, 0 AS unit_id, 0 AS id, NULL AS starts_on, NULL AS ends_on, u.display_name FROM %i m LEFT JOIN %i u ON u.ID = m.user_id WHERE m.org_id = %d AND m.left_at IS NULL AND m.roles IN (' . MemberRole::values_sql( MemberRole::MANAGER->value ) . ')', Db::table( 'org_members' ), $wpdb->users, $org_id )->add( SqlPart::of( ' UNION ALL SELECT 2 AS rl_kind, ra.user_id, ra.roles, ra.unit_id, ra.id, ra.starts_on, ra.ends_on, u.display_name FROM %i ra', Db::table( 'role_assignments' ) ) )->add( InForce::join( 'ra' ) )->add( SqlPart::of( ' LEFT JOIN %i u ON u.ID = ra.user_id WHERE ra.org_id = %d AND ra.open_slot = 1', $wpdb->users, $org_id ) );
		if ( $courses ) {
			$sql = $sql->add( SqlPart::of(
				' UNION ALL SELECT 3 AS rl_kind, 0 AS user_id, COUNT(*) AS roles, c.unit_id, 0 AS id, NULL AS starts_on, NULL AS ends_on, NULL AS display_name FROM %i c WHERE c.org_id = %d AND c.state = %d AND c.kind = %d GROUP BY c.unit_id
				UNION ALL SELECT 3 AS rl_kind, 0 AS user_id, COUNT(*) AS roles, o.unit_id, 0 AS id, NULL AS starts_on, NULL AS ends_on, NULL AS display_name FROM %i o WHERE o.org_id = %d AND o.state = %d GROUP BY o.unit_id',
				Db::table( 'cohorts' ),
				$org_id,
				Cohort::ACTIVE,
				CohortKind::COURSE_INTAKE->value,
				Db::table( 'offerings' ),
				$org_id,
				Offering::OPEN
			) );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		$rows = Db::rows( $sql->add( ' ORDER BY rl_kind, unit_id, id, user_id' ) );
		$out  = array(
			'managers'    => array(),
			'units'       => array(),
			'fingerprint' => array( 0, 0, 0, 0 ),
			'courses'     => $courses ? array() : null,
		);
		foreach ( $rows as $row ) {
			if ( 3 === (int) $row['rl_kind'] ) {
				$out['courses'][ (int) $row['unit_id'] ] = ( $out['courses'][ (int) $row['unit_id'] ] ?? 0 ) + (int) $row['roles'];
				continue;
			}
			$display = sanitize_text_field( (string) ( $row['display_name'] ?? '' ) );
			if ( 1 === (int) $row['rl_kind'] ) {
				$out['fingerprint'][3] ^= self::hash60( array( (int) $row['user_id'], (int) $row['roles'] ) );
				$out['managers'][]      = array(
					'user_id' => (int) $row['user_id'],
					'display' => $display,
				);
				continue;
			}
			$out['fingerprint'] = array( max( $out['fingerprint'][0], (int) $row['id'] ), $out['fingerprint'][1] + 1, $out['fingerprint'][2] ^ self::assignment_hash( $row, $day ), $out['fingerprint'][3] );
			if ( ( (int) $row['roles'] & MemberRole::MANAGER->value ) === 0 ) {
				continue;
			}
			$starts                                  = null === $row['starts_on'] || '' === (string) $row['starts_on'] ? null : (string) $row['starts_on'];
			$ends                                    = null === $row['ends_on'] || '' === (string) $row['ends_on'] ? null : (string) $row['ends_on'];
			$out['units'][ (int) $row['unit_id'] ][] = array(
				'assignment_id' => (int) $row['id'],
				'user_id'       => (int) $row['user_id'],
				'display'       => $display,
				'roles'         => MemberRole::slugs( (int) $row['roles'] ),
				'starts_on'     => $starts,
				'ends_on'       => $ends,
				'in_force'      => InForce::holds( $starts, $ends, $day ),
			);
		}
		return $out;
	}

	public static function looks( Org $org ): array {
		return $org->settings->unit_looks ? Services::unit_settings()->looks( $org->id ) : array();
	}

	public static function structure( OrgSettings $settings ): array {
		return array(
			'levels'      => $settings->to_array()['levels'],
			'types'       => $settings->types,
			'types_next'  => $settings->types_next,
			'words'       => array( $settings->unit_word, $settings->cohort_word, $settings->manager_word ),
			'presets'     => array( $settings->multi_unit, $settings->multi_org ),
			'ui_template' => $settings->ui_template,
		);
	}

	public static function rev( array $rows, OrgSettings $settings, array $looks, array $fingerprint ): string {
		$units = array();
		foreach ( $rows as $row ) {
			$units[] = array( $row['id'], $row['parent_id'], $row['position'], $row['state'], $row['type_id'], $row['seat_limit'], $row['updated_at'] . '|' . md5( $row['name'] . "\0" . $row['address'] ) );
		}
		return Rev::of( $units, self::structure( $settings ), $looks, $fingerprint );
	}

	public static function rev_of( Org $org ): string {
		return self::rev( self::rows( $org->id ), $org->settings, self::looks( $org ), self::fingerprint( $org->id, false, InForce::day_in( $org->timezone ) ) );
	}

	public static function preorder( array $rows, bool $archived = false ): array {
		$children = array();
		$root     = 0;
		foreach ( $rows as $id => $row ) {
			if ( 0 === $row['depth'] ) {
				$root = $id;
				continue;
			}
			$children[ $row['parent_id'] ][] = $id;
		}
		foreach ( $children as $parent => $ids ) {
			usort( $ids, static fn( int $a, int $b ): int => array( $rows[ $a ]['position'], $a ) <=> array( $rows[ $b ]['position'], $b ) );
			$children[ $parent ] = $ids;
		}
		$out  = array();
		$walk = static function ( int $id ) use ( &$walk, &$out, $children, $rows, $archived ): void {
			$row  = $rows[ $id ];
			$show = 0 === $row['depth'] || ( $archived ? OrgUnit::ARCHIVED === $row['state'] : OrgUnit::ACTIVE === $row['state'] );
			if ( $show ) {
				$out[] = $id;
			}
			if ( ! $archived && OrgUnit::ACTIVE !== $row['state'] ) {
				return;
			}
			foreach ( $children[ $id ] ?? array() as $child ) {
				$walk( $child );
			}
		};
		if ( $root > 0 ) {
			$walk( $root );
		}
		return $out;
	}

	public static function ranks( array $rows ): array {
		$groups = array();
		$out    = array();
		foreach ( $rows as $id => $row ) {
			$out[ $id ] = $row['position'];
			if ( OrgUnit::ACTIVE === $row['state'] && $row['depth'] > 0 ) {
				$groups[ $row['parent_id'] ][] = $id;
			}
		}
		foreach ( $groups as $ids ) {
			usort( $ids, static fn( int $a, int $b ): int => array( $rows[ $a ]['position'], $a ) <=> array( $rows[ $b ]['position'], $b ) );
			foreach ( $ids as $i => $id ) {
				$out[ $id ] = $i + 1;
			}
		}
		return $out;
	}

	public static function ancestors( array $rows, int $id ): array {
		$out  = array();
		$seen = array();
		$at   = $rows[ $id ]['parent_id'] ?? 0;
		while ( $at > 0 && isset( $rows[ $at ] ) && ! isset( $seen[ $at ] ) ) {
			$out[]       = $at;
			$seen[ $at ] = true;
			$at          = $rows[ $at ]['parent_id'];
		}
		return $out;
	}

	public static function subtree( array $rows, int $id, bool $active_only = false ): array {
		$children = array();
		foreach ( $rows as $uid => $row ) {
			if ( $row['depth'] > 0 ) {
				$children[ $row['parent_id'] ][] = $uid;
			}
		}
		$out   = array();
		$stack = array( $id );
		while ( array() !== $stack ) {
			$at = array_pop( $stack );
			if ( ! isset( $rows[ $at ] ) || ( $active_only && OrgUnit::ACTIVE !== $rows[ $at ]['state'] ) ) {
				continue;
			}
			$out[] = $at;
			foreach ( array_reverse( $children[ $at ] ?? array() ) as $child ) {
				$stack[] = $child;
			}
		}
		return $out;
	}

	public static function visibility( Org $org, Actor $actor, array $rows ): array {
		$scope = OrgScope::for_user( $actor->user_id );
		if ( $actor->is_trusted() || $scope->is_site_wide() || $scope->can_manage( $org->id ) ) {
			return array(
				'all'       => true,
				'manages'   => array(),
				'own'       => array(),
				'context'   => array(),
				'multi_org' => array(
					'on'  => Services::orgs()->may_switch_multi_org( $org->id, $actor, true ),
					'off' => Services::orgs()->may_switch_multi_org( $org->id, $actor, false ),
				),
			);
		}
		$manages = array();
		foreach ( $scope->unit_roles( $org->id ) as $unit_id => $bits ) {
			if ( ( $bits & MemberRole::MANAGER->value ) !== 0 && isset( $rows[ (int) $unit_id ] ) ) {
				$manages[] = (int) $unit_id;
			}
		}
		$own     = array();
		$context = array();
		foreach ( $manages as $unit_id ) {
			foreach ( self::subtree( $rows, $unit_id ) as $id ) {
				$own[ $id ] = true;
			}
		}
		foreach ( $manages as $unit_id ) {
			foreach ( self::ancestors( $rows, $unit_id ) as $id ) {
				if ( ! isset( $own[ $id ] ) ) {
					$context[ $id ] = true;
				}
			}
		}
		return array(
			'all'     => false,
			'manages' => $manages,
			'own'     => $own,
			'context' => $context,
		);
	}

	public static function manages( array $vis, array $rows, int $id ): bool {
		if ( $vis['all'] ) {
			return $id > 0;
		}
		if ( $id <= 0 || ! isset( $rows[ $id ] ) ) {
			return false;
		}
		$chain = array_merge( array( $id ), self::ancestors( $rows, $id ) );
		return array() !== array_intersect( $chain, $vis['manages'] );
	}

	public static function flags( OrgSettings $settings, array $row ): int {
		if ( 0 === $row['depth'] ) {
			return Level::ALL;
		}
		if ( $settings->type_mode() ) {
			return $settings->type( $row['type_id'] )?->flags ?? 0;
		}
		return $settings->level( $row['depth'] )?->flags ?? 0;
	}

	public static function has_child_types( OrgSettings $settings, array $row ): bool {
		if ( $row['depth'] + 1 > OrgUnitService::MAX_DEPTH ) {
			return false;
		}
		if ( ! $settings->type_mode() ) {
			return null !== $settings->level( $row['depth'] + 1 );
		}
		if ( 0 === $row['depth'] ) {
			foreach ( $settings->types() as $type ) {
				if ( $type->top ) {
					return true;
				}
			}
			return false;
		}
		return array() !== ( $settings->type( $row['type_id'] )?->children ?? array() );
	}

	public static function unit_shapes( Org $org, array $ids, array $ctx ): array {
		$rows     = $ctx['rows'];
		$settings = $org->settings;
		$members  = $ctx['counts']['members'] ?? array();
		$subtree  = self::subtree_members( $rows, $members );
		$vis      = $ctx['vis'];
		$org_wide = $vis['all'];
		$out      = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $rows[ $id ] ) ) {
				continue;
			}
			$row     = $rows[ $id ];
			$root    = 0 === $row['depth'];
			$context = ! $org_wide && isset( $vis['context'][ $id ] );
			$top     = self::apparent_unit( $rows ) === $id;
			$shape   = array(
				'id'        => $id,
				'parent_id' => $top ? 0 : $row['parent_id'],
				'depth'     => $row['depth'],
				'position'  => $ctx['ranks'][ $id ] ?? $row['position'],
				'state'     => $row['state'],
				'name'      => $row['name'],
			);
			if ( ! empty( $ctx['names'][ $id ] ) ) {
				$shape['names'] = $ctx['names'][ $id ];
			}
			$shape['address']    = $row['address'];
			$shape['type_id']    = $row['type_id'];
			$shape['seat_limit'] = $row['seat_limit'];
			if ( null !== $row['seat_limit'] && ! $context ) {
				$shape['seats_used'] = $subtree[ $id ] ?? 0;
			}
			if ( isset( $ctx['looks'][ $id ] ) && '' !== $ctx['looks'][ $id ] ) {
				$shape['ui_template'] = $ctx['looks'][ $id ];
			}
			$shape['members']         = $context ? 0 : (int) ( $members[ $root ? 0 : $id ] ?? 0 );
			$shape['members_subtree'] = $context ? 0 : (int) ( $subtree[ $id ] ?? 0 );
			$shape['managers']        = $context || $root ? array() : ( $ctx['people']['units'][ $id ] ?? array() );
			$shape['can']             = $context ? array_fill_keys( Payload::UNIT_CAN, false ) : self::can( $org, $row, $ctx );
			if ( $top ) {
				$shape['can'] = array_merge( $shape['can'], array_fill_keys( array( 'move_out', 'type', 'archive', 'restore', 'delete' ), false ) );
			}
			if ( $context ) {
				$shape['context'] = true;
			}
			$out[] = $shape;
		}
		return $out;
	}

	public static function subtree_members( array $rows, array $members ): array {
		$out = array();
		foreach ( $rows as $id => $row ) {
			$out[ $id ] = 0 === $row['depth'] ? (int) ( $members[0] ?? 0 ) : ( OrgUnit::ACTIVE === $row['state'] ? (int) ( $members[ $id ] ?? 0 ) : 0 );
		}
		$order = array_keys( $rows );
		usort( $order, static fn( int $a, int $b ): int => $rows[ $b ]['depth'] <=> $rows[ $a ]['depth'] );
		foreach ( $order as $id ) {
			$row = $rows[ $id ];
			if ( $row['depth'] > 0 && OrgUnit::ACTIVE === $row['state'] && isset( $out[ $row['parent_id'] ] ) ) {
				$out[ $row['parent_id'] ] += $out[ $id ];
			}
		}
		return $out;
	}

	private static function can( Org $org, array $row, array $ctx ): array {
		$rows     = $ctx['rows'];
		$vis      = $ctx['vis'];
		$settings = $org->settings;
		$id       = $row['id'];
		$root     = 0 === $row['depth'];
		$active   = OrgUnit::ACTIVE === $row['state'];
		$self     = $root ? $vis['all'] : self::manages( $vis, $rows, $id );
		$above         = ! $root && self::manages( $vis, $rows, $row['parent_id'] );
		$flags         = self::flags( $settings, $row );
		$parent_active = ! $root && isset( $rows[ $row['parent_id'] ] ) && OrgUnit::ACTIVE === $rows[ $row['parent_id'] ]['state'];
		return array(
			'add'      => $self && $active && self::has_child_types( $settings, $row ),
			'rename'   => ! $root && $self,
			'move_out' => ! $root && $active && $above,
			'type'     => ! $root && $active && $above && $settings->type_mode(),
			'pool'     => ! $root && $active && $above && ( $flags & Level::ALLOWS_WALLET ) === Level::ALLOWS_WALLET,
			'archive'  => ! $root && $active && $above,
			'restore'  => ! $root && ! $active && $above && $parent_active,
			'delete'   => ! $root && ! $active && $above,
			'roles'    => ! $root && $active && $self && ( $flags & Level::ALLOWS_MANAGERS ) === Level::ALLOWS_MANAGERS,
			'look'     => $vis['all'],
		);
	}

	public static function names( array $rows, array $ids ): array {
		if ( ! Providers::current()->supports_strings() || count( Names::languages() ) < 2 ) {
			return array();
		}
		$base = array();
		foreach ( $ids as $id ) {
			if ( isset( $rows[ $id ] ) && $rows[ $id ]['depth'] > 0 && '' !== $rows[ $id ]['name'] ) {
				$base[ $id ] = $rows[ $id ]['name'];
			}
		}
		if ( array() === $base ) {
			return array();
		}
		$out = array();
		foreach ( Names::other_languages() as $lang ) {
			foreach ( Services::strings()->translate_many( TextObject::LOCATION, $base, $lang ) as $id => $text ) {
				if ( '' !== (string) $text && $text !== $base[ $id ] ) {
					$out[ (int) $id ][ (string) $lang ] = (string) $text;
				}
			}
		}
		return $out;
	}

	public static function kinds( Org $org, string $lang ): array {
		$settings = $org->settings;
		if ( $settings->type_mode() ) {
			$types  = array();
			$titles = UnitTypes::manager_titles( $org, '' !== $lang ? $lang : Switcher::current() );
			foreach ( $settings->types() as $type ) {
				$types[] = array(
					'id'               => $type->id,
					'key'              => $type->key,
					'singular'         => UnitLabels::label( $org, $type->id, false, $lang ),
					'plural'           => UnitLabels::label( $org, $type->id, true, $lang ),
					'icon'             => $type->icon,
					'flags'            => $type->flags,
					'top'              => $type->top,
					'children'         => array_values( $type->children ),
					'manager_singular' => $titles[ $type->id ][0] ?? '',
					'manager_plural'   => $titles[ $type->id ][1] ?? '',
				);
			}
			return array( 'types' => $types );
		}
		$levels = array();
		foreach ( $settings->levels() as $level ) {
			$levels[] = array(
				'depth'    => $level->depth,
				'singular' => UnitLabels::level( $org->id, $level->depth, false, $lang ),
				'plural'   => UnitLabels::level( $org->id, $level->depth, true, $lang ),
				'flags'    => $level->flags,
			);
		}
		return array( 'levels' => $levels );
	}

	public static function org_shape( Org $org, array $ctx, string $lang ): array {
		$settings = $org->settings;
		$word     = static function ( string $name ) use ( $org, $lang ): ?array {
			$singular = UnitTypes::word( $org, $name, false, $lang );
			return null === $singular ? null : array(
				'singular' => $singular,
				'plural'   => (string) UnitTypes::word( $org, $name, true, $lang ),
			);
		};
		$names    = null;
		if ( Providers::current()->supports_strings() && count( Names::languages() ) > 1 ) {
			$names = array();
			foreach ( Names::other_languages() as $other ) {
				$text = (string) ( Services::strings()->translate_many( TextObject::ORG, array( $org->id => $org->name ), $other )[ $org->id ] ?? '' );
				if ( '' !== $text && $text !== $org->name ) {
					$names[ (string) $other ] = $text;
				}
			}
			$names = array() === $names ? null : $names;
		}
		$manage = $ctx['vis']['all'];
		$used   = array_sum( array_map( 'intval', $ctx['counts']['members'] ?? array() ) );
		$top = self::apparent_unit( $ctx['rows'] );
		if ( $top > 0 ) {
			$names = self::names( $ctx['rows'], array( $top ) )[ $top ] ?? null;
		}
		$out = array(
			'id'               => $org->id,
			'name'             => $top > 0 ? (string) $ctx['rows'][ $top ]['name'] : $org->name,
			'names'            => $names,
			'mode'             => $settings->type_mode() ? 'types' : 'levels',
			'template'         => $settings->template,
			'default_levels'   => $settings->default_levels(),
			'words'            => array(
				'unit'    => $word( 'unit_word' ),
				'cohort'  => $word( 'cohort_word' ),
				'manager' => $top > 0 ? self::top_title( $org, (int) $ctx['rows'][ $top ]['type_id'], (int) $ctx['rows'][ $top ]['depth'], $lang ) : $word( 'manager_word' ),
			),
			'manager_neutral'  => ManagerTitles::neutral( $lang ),
			'presets'          => array(
				'multi_unit' => $settings->multi_unit,
				'multi_org'  => $settings->multi_org,
			),
			'multi_org_switch' => $manage && ! empty( $ctx['vis']['multi_org'][ $settings->multi_org ? 'off' : 'on' ] ),
			'ui_template'      => $settings->ui_template,
			'seat_limit'       => $org->seat_limit,
			'seats_used'       => $manage ? $used : 0,
			'managers'         => $manage ? $ctx['people']['managers'] : array(),
			'can'              => array_fill_keys( Payload::ORG_CAN, $manage ),
		);
		$courses = $ctx['people']['courses'] ?? null;
		if ( is_array( $courses ) ) {
			$out['courses'] = $manage ? array_sum( $courses ) : array_sum( array_intersect_key( $courses, $ctx['vis']['own'] ) );
		}
		return $out;
	}

	private static function top_title( Org $org, int $type_id, int $depth, string $lang ): ?array {
		$title = ManagerTitles::for_type( $org, $org->settings->type_mode() ? $type_id : $depth, $lang );
		return ManagerTitles::is_neutral( $title, $lang ) ? null : $title;
	}

	public static function visible_ids( array $rows, array $vis, bool $archived ): array {
		$top  = self::apparent_unit( $rows );
		$cut  = $top > 0 ? array_flip( self::subtree( $rows, $top ) ) : null;
		$sees = static fn( int $id ): bool => $vis['all'] || isset( $vis['own'][ $id ] ) || isset( $vis['context'][ $id ] );
		$out  = $top > 0 && $archived && $sees( $top ) ? array( $top ) : array();
		foreach ( self::preorder( $rows, $archived ) as $id ) {
			if ( null !== $cut && ( ! isset( $cut[ $id ] ) || ( $archived && $id === $top ) ) ) {
				continue;
			}
			if ( $vis['all'] || isset( $vis['own'][ $id ] ) || ( isset( $vis['context'][ $id ] ) && ( ! $archived || 0 === $rows[ $id ]['depth'] ) ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function apparent_unit( array $rows ): int {
		$first = reset( $rows );
		$unit  = is_array( $first ) ? ApparentRoot::unit_in( (int) $first['org_id'] ) : 0;
		return $unit > 0 && isset( $rows[ $unit ] ) ? $unit : 0;
	}

	public static function apparent_shape( Org $org, Actor $actor, array $rows, string $lang ): ?array {
		$top = self::apparent_unit( $rows );
		if ( $top <= 0 ) {
			return null;
		}
		$out = array(
			'unit_id' => $top,
			'depth'   => (int) $rows[ $top ]['depth'],
		);
		if ( OrgScope::for_user( $actor->user_id )->is_site_wide() && ! ApparentRoot::hides() ) {
			$name_lang = '' === $lang || \RoosterLMS\I18n\Strings::writes_stored( $lang ) ? '' : $lang;
			$above     = array_values( array_filter( array_reverse( self::ancestors( $rows, $top ) ), static fn( int $id ): bool => $rows[ $id ]['depth'] > 0 ) );
			$names     = array() === $above ? array() : Services::org_unit_repo()->names( $above, $name_lang );
			$org_name  = '' === $name_lang ? $org->name : (string) ( Services::strings()->translate_many( TextObject::ORG, array( $org->id => $org->name ), $name_lang )[ $org->id ] ?? $org->name );
			$path      = array(
				array(
					'kind' => 'org',
					'id'   => $org->id,
					'name' => $org_name,
				),
			);
			foreach ( $above as $id ) {
				$path[] = array(
					'kind' => 'unit',
					'id'   => $id,
					'name' => (string) ( $names[ $id ] ?? $rows[ $id ]['name'] ),
				);
			}
			$out['path'] = $path;
		}
		return $out;
	}

	public static function whole( Org $org, Actor $actor, string $lang = '', bool $locked = false ): array {
		$lang         = '' !== $lang ? $lang : Language::normalize( Providers::current()->current_language() );
		$ctx          = self::context( $org, $actor, self::rows( $org->id, $locked ) );
		$ids          = self::visible_ids( $ctx['rows'], $ctx['vis'], false );
		$ctx['names'] = self::names( $ctx['rows'], $ids );
		return array(
			'rev'   => self::rev( $ctx['rows'], $org->settings, $ctx['looks'], $ctx['people']['fingerprint'] ),
			'org'   => self::org_shape( $org, $ctx, $lang ),
			'units' => self::unit_shapes( $org, $ids, $ctx ),
		) + self::kinds( $org, $lang );
	}

	public static function context( Org $org, Actor $actor, array $rows, bool $courses = false ): array {
		return array(
			'rows'   => $rows,
			'counts' => UnitsController::counts( $org->id, InForce::day_in( $org->timezone ) ),
			'people' => self::people( $org->id, $courses, InForce::day_in( $org->timezone ) ),
			'looks'  => self::looks( $org ),
			'vis'    => self::visibility( $org, $actor, $rows ),
			'ranks'  => self::ranks( $rows ),
			'names'  => array(),
		);
	}

	public static function payload( Org $org, Actor $actor, array $opts ): array {
		$archived = ! empty( $opts['archived'] );
		$lang     = is_string( $opts['lang'] ?? null ) ? Language::normalize( (string) $opts['lang'] ) : '';
		$default  = Language::normalize( Providers::current()->default_language() );
		$lang     = '' !== $lang ? $lang : Language::normalize( Providers::current()->current_language() );
		$lang     = '' !== $lang ? $lang : $default;
		$rows     = self::rows( $org->id );
		Services::org_unit_repo()->prime( $org->id, $rows );
		$if_rev = is_string( $opts['if_rev'] ?? null ) ? (string) $opts['if_rev'] : '';
		if ( '' !== $if_rev ) {
			$rev = self::rev( $rows, $org->settings, self::looks( $org ), self::fingerprint( $org->id, false, InForce::day_in( $org->timezone ) ) );
			if ( $rev === $if_rev ) {
				return array(
					'rev'       => $rev,
					'unchanged' => true,
				);
			}
		}
		$ctx          = self::context( $org, $actor, $rows, true );
		$ids          = self::visible_ids( $rows, $ctx['vis'], $archived );
		$ctx['names'] = self::names( $rows, $ids );
		$out          = array(
			'api' => Payload::API,
			'rev' => self::rev( $rows, $org->settings, $ctx['looks'], $ctx['people']['fingerprint'] ),
			'org' => self::org_shape( $org, $ctx, $lang ),
		) + self::kinds( $org, $lang ) + array(
			'types_next' => $org->settings->types_next,
			'max_depth'  => OrgUnitService::MAX_DEPTH,
			'limits'     => Payload::LIMITS,
			'units'      => self::unit_shapes( $org, $ids, $ctx ),
			'looks'      => Looks::for_builder(),
		);
		$apparent     = self::apparent_shape( $org, $actor, $rows, $lang );
		if ( null !== $apparent ) {
			$out['apparent_root'] = $apparent;
		}
		$prefs = $actor->user_id > 0 ? Prefs::get( $actor->user_id, self::PREFS_KEY ) : null;
		if ( is_array( $prefs ) && array() !== $prefs ) {
			$out['prefs'] = $prefs;
		}
		$pane = $actor->user_id > 0 ? Prefs::get( $actor->user_id, Prefs::BUILDER_PANE ) : null;
		if ( is_array( $pane ) && array() !== $pane ) {
			$out['pane'] = $pane;
		}
		$out['editing_lang'] = $lang;
		$out['default_lang'] = $default;
		return $out;
	}

	public static function lang( string $lang ): string {
		$lang = Language::normalize( $lang );
		return '' !== $lang ? $lang : Language::normalize( Providers::current()->current_language() );
	}

	public static function types_by_id( OrgSettings $settings ): array {
		$out = array();
		foreach ( $settings->type_mode() ? $settings->types() : array() as $type ) {
			$out[ $type->id ] = $type;
		}
		return $out;
	}
}
