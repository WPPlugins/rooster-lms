<?php

namespace RoosterLMS\Orgs\Builder;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Orgs\Level;
use RoosterLMS\Orgs\Levels;
use RoosterLMS\Orgs\Org;
use RoosterLMS\Orgs\OrgUnit;
use RoosterLMS\Orgs\OrgUnitService;
use RoosterLMS\Orgs\Templates;
use RoosterLMS\Orgs\UnitLabels;
use RoosterLMS\Rest\UnitsController;

defined( 'ABSPATH' ) || exit;

final class ImpactOf {

	public static function run( Org $org, Actor $actor, array $op ): array {
		$name = (string) $op['op'];
		$out  = array(
			'members'          => 0,
			'members_subtree'  => 0,
			'extras'           => 0,
			'managers'         => 0,
			'cohorts_open'     => 0,
			'offerings_open'   => 0,
			'pools'            => 0,
			'moves_members_to' => null,
			'units_affected'   => array(),
		);
		if ( in_array( $name, array( 'type.update', 'type.remove', 'template.apply' ), true ) ) {
			Authorize::org_write( $actor, $org->id );
			return self::of_types( $org, $actor, $op, $out );
		}
		$rows = Tree::rows( $org->id );
		$id   = is_numeric( $op['id'] ?? null ) ? (int) $op['id'] : 0;
		$row  = $rows[ $id ] ?? null;
		if ( null === $row || ! self::in_branch( $rows, $id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( 0 === $row['depth'] ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		if ( in_array( $name, Batch::TOP_FIXED, true ) && Tree::apparent_unit( $rows ) === $id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'apparent_root' ) );
		}
		if ( 'unit.delete' === $name ) {
			Authorize::unit_delete( $actor, $org->id, $row['parent_id'] );
		} else {
			Authorize::unit_write( $actor, $org->id, $row['parent_id'] );
		}
		$refused = null;
		$units   = array( $id );
		switch ( $name ) {
			case 'unit.archive':
				$branch = Tree::subtree( $rows, $id, true );
				if ( ! empty( $op['cascade'] ) ) {
					$units = $branch;
					if ( count( $branch ) > OrgUnitService::MAX_CASCADE ) {
						$refused = array(
							'reason' => 'cascade_too_big',
							'count'  => count( $branch ),
						);
						$units   = array_slice( $branch, 0, OrgUnitService::MAX_CASCADE );
					}
				} elseif ( count( $branch ) > 1 ) {
					$refused = array(
						'reason' => 'has_children',
						'count'  => count( $branch ) - 1,
					);
				}
				$out['moves_members_to'] = self::members_to( $org, $rows, $id );
				break;
			case 'unit.move':
				$parent = is_numeric( $op['parent'] ?? null ) ? (int) $op['parent'] : 0;
				if ( isset( $rows[ $parent ] ) && ! self::in_branch( $rows, $parent ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( ! isset( $rows[ $parent ] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
				}
				Authorize::unit_write( $actor, $org->id, $parent );
				$units   = Tree::subtree( $rows, $id, true );
				$refused = self::move_refusal( $org, $rows, $id, $parent, isset( $op['type_id'] ) ? (int) $op['type_id'] : 0, $units );
				break;
			case 'unit.type':
				$type = $org->settings->type( (int) ( $op['type_id'] ?? 0 ) );
				if ( ! $org->settings->type_mode() || null === $type ) {
					$refused = array( 'reason' => 'type' );
				} else {
					$refused = self::type_refusal( $org, $rows, $id, $type );
				}
				break;
			case 'unit.delete':
				$units = Tree::subtree( $rows, $id );
				if ( count( $units ) > 1 ) {
					$refused = array(
						'reason' => 'in_use',
						'count'  => count( $units ) - 1,
					);
				}
				break;
		}
		$out = self::counts( $org, $rows, $units, $id, $out );
		if ( 'unit.delete' === $name && null === $refused && ( $out['members'] > 0 || $out['managers'] > 0 || $out['cohorts_open'] > 0 || $out['offerings_open'] > 0 ) ) {
			$refused = array( 'reason' => 'in_use' );
		}
		$out['units_affected'] = array_slice( $units, 0, OrgUnitService::MAX_CASCADE );
		$out['addons']         = Impact::addons( $org, $op, $out['units_affected'] );
		if ( null !== $refused ) {
			$out['refused'] = $refused;
		}
		return $out;
	}

	private static function counts( Org $org, array $rows, array $units, int $id, array $out ): array {
		global $wpdb;
		$counts                 = UnitsController::counts( $org->id, \RoosterLMS\Orgs\InForce::day_in( $org->timezone ) );
		$out['members']         = (int) ( $counts['members'][ $id ] ?? 0 );
		$out['members_subtree'] = 0;
		$out['managers']        = 0;
		$out['pools']           = 0;
		foreach ( $units as $unit ) {
			$out['members_subtree'] += (int) ( $counts['members'][ $unit ] ?? 0 );
			$out['managers']        += (int) ( $counts['managers'][ $unit ] ?? 0 );
			$out['pools']           += null !== ( $rows[ $unit ]['seat_limit'] ?? null ) ? 1 : 0;
		}
		if ( array() === $units ) {
			return $out;
		}
		if ( $org->settings->multi_unit ) {
			$extras        = Services::placement_repo()->open_extras_at_sql( 'u.id' );
			$out['extras'] = (int) Db::value( SqlPart::of( 'SELECT COALESCE(SUM(' )->add( $extras )->add( '), 0)' )->add( SqlPart::of( ' FROM %i u WHERE u.org_id = %d AND u.id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_units' ), $org->id ), $units ) ) ) );
		}
		$row                   = Db::row(

				'SELECT ( SELECT COUNT(*) FROM %i c WHERE c.org_id = %d AND c.state = 1 AND c.unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') ) AS cohorts, ( SELECT COUNT(*) FROM %i o WHERE o.org_id = %d AND o.state = 1 AND o.unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') ) AS offerings',
				array_merge( array( Db::table( 'cohorts' ), $org->id ), $units, array( Db::table( 'offerings' ), $org->id ), $units )

		);
		$out['cohorts_open']   = (int) ( $row['cohorts'] ?? 0 );
		$out['offerings_open'] = (int) ( $row['offerings'] ?? 0 );
		return $out;
	}

	private static function in_branch( array $rows, int $id ): bool {
		$top = Tree::apparent_unit( $rows );
		return $top <= 0 || $id === $top || in_array( $top, Tree::ancestors( $rows, $id ), true );
	}

	private static function members_to( Org $org, array $rows, int $id ): array {
		$top    = Tree::apparent_unit( $rows );
		$passed = $top > 0 && $id === $top;
		foreach ( Tree::ancestors( $rows, $id ) as $up ) {
			if ( 0 === $rows[ $up ]['depth'] || $passed ) {
				break;
			}
			$passed = $up === $top;
			if ( ( Tree::flags( $org->settings, $rows[ $up ] ) & Level::ALLOWS_MEMBERS ) === Level::ALLOWS_MEMBERS ) {
				return array(
					'unit_id' => $up,
					'label'   => $rows[ $up ]['name'],
				);
			}
		}
		return array(
			'unit_id' => 0,
			'label'   => $top > 0 ? \RoosterLMS\Orgs\ApparentRoot::name() : $org->name,
		);
	}

	private static function move_refusal( Org $org, array $rows, int $id, int $parent_id, int $type_id, array $branch ): ?array {
		if ( in_array( $parent_id, $branch, true ) ) {
			return array( 'reason' => 'cycle' );
		}
		if ( OrgUnit::ACTIVE !== $rows[ $parent_id ]['state'] ) {
			return array( 'reason' => 'parent' );
		}
		$below = 0;
		foreach ( $branch as $unit ) {
			$below = max( $below, $rows[ $unit ]['depth'] - $rows[ $id ]['depth'] );
		}
		if ( $rows[ $parent_id ]['depth'] + 1 + $below > min( OrgUnitService::MAX_DEPTH, $org->settings->max_depth() ) ) {
			return array( 'reason' => 'depth' );
		}
		if ( $org->settings->type_mode() ) {
			$allowed = array_map( static fn( $t ): int => $t->id, UnitLabels::child_types( $org, $parent_id ) );
			if ( ! in_array( $type_id > 0 ? $type_id : $rows[ $id ]['type_id'], $allowed, true ) ) {
				return array( 'reason' => 'type' );
			}
		}
		$inner = null;
		foreach ( $branch as $unit ) {
			if ( null !== $rows[ $unit ]['seat_limit'] ) {
				$inner = max( (int) $inner, $rows[ $unit ]['seat_limit'] );
			}
		}
		if ( null !== $inner ) {
			foreach ( array_merge( array( $parent_id ), Tree::ancestors( $rows, $parent_id ) ) as $up ) {
				if ( $rows[ $up ]['depth'] > 0 && null !== $rows[ $up ]['seat_limit'] ) {
					return $inner > $rows[ $up ]['seat_limit'] ? array(
						'reason'  => 'pool',
						'unit_id' => $up,
					) : null;
				}
			}
		}
		return null;
	}

	private static function type_refusal( Org $org, array $rows, int $id, \RoosterLMS\Orgs\UnitType $type ): ?array {
		$allowed = array_map( static fn( $t ): int => $t->id, UnitLabels::child_types( $org, $rows[ $id ]['parent_id'] ) );
		if ( ! in_array( $type->id, $allowed, true ) ) {
			return array( 'reason' => 'type' );
		}
		foreach ( $rows as $row ) {
			if ( $row['parent_id'] === $id && OrgUnit::ACTIVE === $row['state'] && ! $type->may_contain( $row['type_id'] ) ) {
				return array(
					'reason'  => 'type_children',
					'type_id' => $row['type_id'],
				);
			}
		}
		if ( null !== $rows[ $id ]['seat_limit'] && ! $type->allows( Level::ALLOWS_WALLET ) ) {
			return array(
				'reason' => 'type_flags',
				'flag'   => 'wallet',
			);
		}
		return null;
	}

	private static function of_types( Org $org, Actor $actor, array $op, array $out ): array {
		$rows  = Tree::rows( $org->id );
		$name  = (string) $op['op'];
		$units = array();
		$type  = is_numeric( $op['id'] ?? null ) ? (int) $op['id'] : 0;
		foreach ( $rows as $id => $row ) {
			if ( $row['depth'] > 0 && OrgUnit::ACTIVE === $row['state'] && ( 'template.apply' === $name || ( $org->settings->type_mode() && $row['type_id'] === $type ) ) ) {
				$units[] = $id;
			}
		}
		$refused = null;
		if ( 'type.remove' === $name && array() !== $units ) {
			$refused = array(
				'reason' => 'type_in_use',
				'count'  => count( $units ),
			);
		}
		if ( 'type.update' === $name && isset( $op['flags'] ) && null !== $org->settings->type( $type ) ) {
			$lost = $org->settings->type( $type )->flags & ~ (int) $op['flags'];
			foreach ( array(
				'members'  => Level::ALLOWS_MEMBERS,
				'wallet'   => Level::ALLOWS_WALLET,
				'managers' => Level::ALLOWS_MANAGERS,
			) as $flag => $bit ) {
				if ( null === $refused && ( $lost & $bit ) !== 0 ) {
					$held = (int) ( Levels::held_types( $org->id, $flag, array( $type ), 0, $org->settings->multi_unit )[ $type ] ?? 0 );
					if ( $held > 0 ) {
						$refused = array(
							'reason' => 'type_flags',
							'flag'   => $flag,
							'count'  => $held,
						);
					}
				}
			}
		}
		if ( 'template.apply' === $name ) {
			$key = is_string( $op['template'] ?? null ) ? $op['template'] : '';
			if ( '' === $key || null === Templates::get( $key ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'template' ) );
			}
			if ( array() !== $units ) {
				$preview = Templates::preview( $org->id, $key, $actor, is_array( $op['map'] ?? null ) ? $op['map'] : null );
				if ( (int) ( $preview['counts']['violations'] ?? 0 ) > 0 ) {
					$refused = array(
						'reason' => 'map',
						'count'  => (int) $preview['counts']['violations'],
					);
				}
			}
		}
		$out                   = self::counts( $org, $rows, $units, 0, $out );
		$out['units_affected'] = array_slice( $units, 0, OrgUnitService::MAX_CASCADE );
		$out['addons']         = Impact::addons( $org, $op, $out['units_affected'] );
		if ( null !== $refused ) {
			$out['refused'] = $refused;
		}
		unset( $actor );
		return $out;
	}
}
