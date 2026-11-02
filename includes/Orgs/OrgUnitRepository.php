<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlName;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class OrgUnitRepository {

	public const CACHE_GROUP = 'rooster_lms';

	public const TREE_TTL = 600;

	private static array $at_shutdown = array();

	private array $uncached = array();

	private array $units = array();

	private array $by_org = array();

	private array $ancestors = array();

	private array $descendants = array();

	public function for_org( int $org_id, bool $archived = false ): array {
		if ( $org_id <= 0 ) {
			return array();
		}
		if ( ! isset( $this->by_org[ $org_id ] ) ) {
			$this->load( $org_id );
		}
		$out    = array();
		$hidden = array();
		foreach ( $this->by_org[ $org_id ] as $id ) {
			$unit = $this->units[ $id ] ?? null;
			if ( null === $unit ) {
				continue;
			}
			if ( ! $archived && ( ! $unit->is_active() || isset( $hidden[ $unit->parent_id ] ) ) ) {
				$hidden[ $unit->id ] = true;
				continue;
			}
			$out[] = $unit;
		}
		return $out;
	}

	public function root( int $org_id ): ?OrgUnit {
		foreach ( $this->for_org( $org_id, true ) as $unit ) {
			if ( $unit->is_root() ) {
				return $unit;
			}
		}
		return null;
	}

	public function children( int $unit_id, bool $archived = false ): array {
		$parent = $this->get( $unit_id );
		if ( null === $parent ) {
			return array();
		}
		$out = array();
		foreach ( $this->for_org( $parent->org_id, true ) as $unit ) {
			if ( $unit->parent_id === $unit_id && ( $archived || $unit->is_active() ) ) {
				$out[] = $unit;
			}
		}
		return $out;
	}

	public function get( int $id ): ?OrgUnit {
		return $this->get_many( array( $id ) )[ $id ] ?? null;
	}

	public function get_many( array $ids ): array {
		$ids  = CourseRepository::ids( $ids );
		$miss = array_values( array_diff( $ids, array_keys( $this->units ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->units[ $id ] = null;
			}
			$rows = Db::rows(

					'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'org_units' ) ), $miss )

			);
			foreach ( $rows as $row ) {
				$unit                     = OrgUnit::from_row( $row );
				$this->units[ $unit->id ] = $unit;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== ( $this->units[ $id ] ?? null ) ) {
				$out[ $id ] = $this->units[ $id ];
			}
		}
		return $out;
	}

	public function ancestor_ids( int $unit_id ): array {
		if ( isset( $this->ancestors[ $unit_id ] ) ) {
			return $this->ancestors[ $unit_id ];
		}
		$unit = $this->units[ $unit_id ] ?? null;
		if ( null !== $unit && isset( $this->by_org[ $unit->org_id ] ) ) {
			$chain = array();
			$seen  = array();
			while ( null !== $unit && ! isset( $seen[ $unit->id ] ) ) {
				$seen[ $unit->id ] = true;
				array_unshift( $chain, $unit->id );
				$unit = $unit->parent_id > 0 ? ( $this->units[ $unit->parent_id ] ?? null ) : null;
			}
			$this->ancestors[ $unit_id ] = $chain;
			return $chain;
		}
		$this->ancestors[ $unit_id ] = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d ORDER BY depth DESC', Db::table( 'org_unit_paths' ), $unit_id ) );
		return $this->ancestors[ $unit_id ];
	}

	public function descendant_ids( int $unit_id ): array {
		if ( ! isset( $this->descendants[ $unit_id ] ) ) {
			$this->descendants[ $unit_id ] = array_map( 'intval', Db::col( 'SELECT descendant_id FROM %i WHERE ancestor_id = %d ORDER BY depth, descendant_id', Db::table( 'org_unit_paths' ), $unit_id ) );
		}
		return $this->descendants[ $unit_id ];
	}

	public function names( array $ids, string $lang = '' ): array {
		$units = $this->get_many( $ids );
		$plain = array();
		$roots = array();
		foreach ( $units as $id => $unit ) {
			if ( $unit->is_root() ) {
				$roots[ $id ] = $unit->org_id;
			} else {
				$plain[ $id ] = $unit->name;
			}
		}
		$names = '' === $lang || array() === $plain ? $plain : Services::strings()->translate_many( TextObject::LOCATION, $plain, $lang );
		if ( array() !== $roots ) {
			$org_names = Services::org_repo()->names( array_values( array_unique( $roots ) ), $lang );
			foreach ( $roots as $id => $org_id ) {
				$names[ $id ] = (string) ( $org_names[ $org_id ] ?? '' );
			}
		}
		$out = array();
		foreach ( array_keys( $units ) as $id ) {
			$out[ $id ] = (string) ( $names[ $id ] ?? '' );
		}
		return $out;
	}

	public function path_labels( array $ids, string $lang = '', string $sep = ' / ' ): array {
		$units = $this->get_many( $ids );
		$paths = array();
		$need  = array();
		foreach ( $units as $id => $unit ) {
			$this->for_org( $unit->org_id, true );
			$above        = ApparentRoot::unit_in( $unit->org_id ) > 0 && ApparentRoot::hides() ? array_flip( ApparentRoot::units_above( $unit->org_id ) ) : array();
			$chain        = array_values(
				array_filter(
					$this->ancestor_ids( $id ),
					fn( int $a ): bool => ( $this->units[ $a ] ?? null )?->depth > 0 && ! isset( $above[ $a ] )
				)
			);
			$paths[ $id ] = $chain;
			foreach ( $chain as $a ) {
				$need[ $a ] = true;
			}
		}
		$names = array() === $need ? array() : $this->names( array_keys( $need ), $lang );
		$out   = array();
		foreach ( $paths as $id => $chain ) {
			$out[ $id ] = implode( $sep, array_map( static fn( int $a ): string => (string) ( $names[ $a ] ?? '' ), $chain ) );
		}
		return $out;
	}

	public function member_ids_in_subtree( int $unit_id, int $role_mask = 0 ): array {
		$unit = $this->get( $unit_id );
		if ( null === $unit ) {
			return array();
		}
		if ( ! $unit->is_root() && true === Services::org_repo()->get( $unit->org_id )?->settings->multi_unit ) {
			return Services::placement_repo()->members_in_subtrees( $unit->org_id, array( $unit_id ), $role_mask );
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT m.user_id FROM %i m WHERE m.org_id = %d AND m.left_at IS NULL', Db::table( 'org_members' ), $unit->org_id );
		if ( $role_mask > 0 && ( $role_mask & MemberRole::LEARNER->value ) === 0 ) {
			$sql = $sql->add( ' AND m.roles IN (' . MemberRole::values_sql( $role_mask ) . ')' );
		} elseif ( $role_mask > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND ( m.roles & %d ) <> 0', $role_mask ) );
		}
		if ( ! $unit->is_root() ) {
			$sql = $sql->add( self::subtree_where( 'm.location_id', array( $unit_id ) ) );
		}
		return array_map( 'intval', Db::col( $sql->add( ' ORDER BY m.user_id' ) ) );
	}

	public static function subtree_where( string $column, ?array $unit_ids ): SqlPart {
		if ( null === $unit_ids ) {
			return SqlPart::of( '' );
		}
		$units = CourseRepository::ids( $unit_ids );
		if ( array() === $units ) {
			return SqlPart::of( ' AND 1 = 0' );
		}
		global $wpdb;
		return SqlPart::of( ' AND ' . SqlName::column( $column ) )->add( SqlPart::of( ' IN (SELECT rlup.descendant_id FROM %i rlup WHERE rlup.ancestor_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . '))', array_merge( array( Db::table( 'org_unit_paths' ) ), $units ) ) );
	}

	public static function salt( int $org_id ): string {
		$salt = wp_cache_get( 'org_salt:' . $org_id, self::CACHE_GROUP );
		if ( ! is_string( $salt ) || '' === $salt ) {
			$salt = self::fresh_salt();
			wp_cache_set( 'org_salt:' . $org_id, $salt, self::CACHE_GROUP );
		}
		return $salt;
	}

	public static function bump( int $org_id ): void {
		if ( $org_id <= 0 ) {
			return;
		}
		$outer = Transaction::in_outer();
		Transaction::after_commit(
			static function () use ( $org_id, $outer ): void {
				self::renew( $org_id );
				if ( $outer ) {
					Services::org_unit_repo()->uncache( $org_id );
					self::$at_shutdown[ $org_id ] = true;
					if ( false === has_action( 'shutdown', array( self::class, 'renew_pending' ) ) ) {
						add_action( 'shutdown', array( self::class, 'renew_pending' ) );
					}
				}
			}
		);
	}

	public static function renew_pending(): void {
		$ids               = array_keys( self::$at_shutdown );
		self::$at_shutdown = array();
		foreach ( $ids as $org_id ) {
			self::renew( (int) $org_id );
		}
	}

	public static function forget_salts( array $org_ids ): void {
		foreach ( CourseRepository::ids( $org_ids ) as $org_id ) {
			wp_cache_delete( 'org_salt:' . $org_id, self::CACHE_GROUP );
		}
	}

	private static function renew( int $org_id ): void {
		wp_cache_set( 'org_salt:' . $org_id, self::fresh_salt(), self::CACHE_GROUP );
	}

	private static function fresh_salt(): string {
		return microtime() . ':' . wp_rand();
	}

	public function uncache( int $org_id ): void {
		$this->uncached[ $org_id ] = true;
	}

	public function forget( ?int $org_id = null ): void {
		unset( $org_id );
		$this->by_org      = array();
		$this->units       = array();
		$this->ancestors   = array();
		$this->descendants = array();
	}

	private function load( int $org_id ): void {
		$cacheable = ! Transaction::in_transaction() && ! isset( $this->uncached[ $org_id ] );
		$key  = $cacheable ? 'org_tree:v2:' . $org_id . ':' . self::salt( $org_id ) : '';
		$rows = $cacheable ? wp_cache_get( $key, self::CACHE_GROUP ) : false;
		if ( ! is_array( $rows ) ) {
			$rows = Db::rows( 'SELECT id, org_id, parent_id, depth, position, name, address, seat_limit, state, type_id FROM %i WHERE org_id = %d ORDER BY depth, position, id', Db::table( 'org_units' ), $org_id );
			if ( $cacheable ) {
				wp_cache_set( $key, $rows, self::CACHE_GROUP, self::TREE_TTL );
			}
		}
		$this->fill( $org_id, $rows );
	}

	public function prime( int $org_id, array $rows ): void {
		if ( $org_id <= 0 || isset( $this->by_org[ $org_id ] ) ) {
			return;
		}
		$this->fill( $org_id, array_values( $rows ) );
	}

	private function fill( int $org_id, array $rows ): void {
		$children = array();
		$units    = array();
		foreach ( $rows as $row ) {
			$unit                           = OrgUnit::from_row( $row );
			$units[ $unit->id ]             = $unit;
			$this->units[ $unit->id ]       = $unit;
			$children[ $unit->parent_id ][] = $unit->id;
		}
		$order = array();
		$stack = array_reverse( array_values( array_filter( array_keys( $units ), static fn( int $id ): bool => 0 === $units[ $id ]->parent_id || ! isset( $units[ $units[ $id ]->parent_id ] ) ) ) );
		$seen  = array();
		while ( array() !== $stack ) {
			$id = array_pop( $stack );
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$order[]     = $id;
			foreach ( array_reverse( $children[ $id ] ?? array() ) as $child ) {
				$stack[] = $child;
			}
		}
		$this->by_org[ $org_id ] = $order;
	}
}
