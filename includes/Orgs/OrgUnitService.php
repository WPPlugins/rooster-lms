<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class OrgUnitService {

	public const MAX_DEPTH = 6;

	private const BATCH = 1000;

	private static int $outer = 0;

	public function create( int $org_id, int $parent_id, string $name, Actor $actor, string $address = '', ?int $seat_limit = null, int $type_id = 0 ): OrgUnit {
		if ( $type_id < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
		}
		Authorize::unit_write( $actor, $org_id, $parent_id );
		$name    = self::name( $name );
		$address = self::address( $address );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		if ( null !== $seat_limit && $seat_limit < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
		}
		\RoosterLMS\Core\Migrator::assert_units_ready();
		$unit = Transaction::run(
			function () use ( $org_id, $parent_id, $name, $address, $seat_limit, $actor, $type_id ): OrgUnit {
			self::tree_lock( $org_id );
				$parent = self::row_locked( $parent_id );
				if ( null === $parent || $org_id !== $parent->org_id || ! $parent->is_active() ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$depth = $parent->depth + 1;
				$org = self::org( $org_id );
				if ( $org->settings->type_mode() ) {
					$allowed = array_map( static fn( UnitType $t ): int => $t->id, UnitLabels::child_types( $org, $parent ) );
					if ( 0 === $type_id && 1 === count( $allowed ) ) {
						$type_id = $allowed[0];
					}
					if ( $depth > self::MAX_DEPTH ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'depth' ) );
					}
					if ( ! in_array( $type_id, $allowed, true ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
					}
					if ( null !== $seat_limit && ! UnitLabels::allows_type( $org, $type_id, Level::ALLOWS_WALLET ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'level' ) );
					}
				} else {
					$level = $org->settings->level( $depth );
					if ( $depth > self::MAX_DEPTH || null === $level ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'depth' ) );
					}
					if ( 0 !== $type_id && $depth !== $type_id ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
					}
					$type_id = 0;
					if ( null !== $seat_limit && ! $level->allows( Level::ALLOWS_WALLET ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'level' ) );
					}
				}
				if ( null !== $seat_limit ) {
					self::assert_pool_fits( $parent_id, null, $seat_limit );
				}
				$now      = Transaction::now();
				$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE parent_id = %d AND state = %d FOR UPDATE', Db::table( 'org_units' ), $parent_id, OrgUnit::ACTIVE ) + 1;
				if ( $type_id > 0 ) {
					if ( null === $seat_limit ) {
						Db::query( 'INSERT INTO %i (org_id, parent_id, depth, position, name, address, seat_limit, state, type_id, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, NULL, %d, %d, %s, %s)', Db::table( 'org_units' ), $org_id, $parent_id, $depth, $position, $name, $address, OrgUnit::ACTIVE, $type_id, $now, $now );
					} else {
						Db::query( 'INSERT INTO %i (org_id, parent_id, depth, position, name, address, seat_limit, state, type_id, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %d, %d, %d, %s, %s)', Db::table( 'org_units' ), $org_id, $parent_id, $depth, $position, $name, $address, $seat_limit, OrgUnit::ACTIVE, $type_id, $now, $now );
					}
				} elseif ( null === $seat_limit ) {
					Db::query( 'INSERT INTO %i (org_id, parent_id, depth, position, name, address, seat_limit, state, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, NULL, %d, %s, %s)', Db::table( 'org_units' ), $org_id, $parent_id, $depth, $position, $name, $address, OrgUnit::ACTIVE, $now, $now );
				} else {
					Db::query( 'INSERT INTO %i (org_id, parent_id, depth, position, name, address, seat_limit, state, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %d, %d, %s, %s)', Db::table( 'org_units' ), $org_id, $parent_id, $depth, $position, $name, $address, $seat_limit, OrgUnit::ACTIVE, $now, $now );
				}
				$id = Db::insert_id();
				Db::query( 'INSERT INTO %i (ancestor_id, descendant_id, depth) VALUES (%d, %d, 0)', Db::table( 'org_unit_paths' ), $id, $id );
				Db::query( 'INSERT INTO %i (ancestor_id, descendant_id, depth) SELECT ancestor_id, %d, depth + 1 FROM %i WHERE descendant_id = %d', Db::table( 'org_unit_paths' ), $id, Db::table( 'org_unit_paths' ), $parent_id );
				( new EventWriter() )->record( new Event( Verb::UNIT_CREATED, $actor, 0, 0, 0, $org_id, 0, (float) $depth, $id ) );
				self::after_write( $org_id, $id, 'created', $actor );
				$unit = new OrgUnit( $id, $org_id, $parent_id, $depth, $position, $name, $address, $seat_limit, OrgUnit::ACTIVE, $type_id );
				Transaction::after_commit(
					static function () use ( $unit ): void {
						Services::strings()->register( TextObject::LOCATION, $unit->id, $unit->name );
						Services::strings()->register( TextObject::LOCATION, $unit->id, $unit->address, 'address' );
					}
				);
				return $unit;
			}
		);
		return $unit;
	}

	public function create_root_in_tx( int $org_id ): OrgUnit {
		\RoosterLMS\Core\Migrator::assert_units_ready();
		$row = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND root_slot = 1 FOR UPDATE', Db::table( 'org_units' ), $org_id );
		if ( null !== $row ) {
			return OrgUnit::from_row( $row );
		}
		$now = Transaction::now();
		Db::query( "INSERT INTO %i (org_id, parent_id, depth, root_slot, position, name, address, seat_limit, state, created_at, updated_at) VALUES (%d, 0, 0, 1, 0, '', '', NULL, %d, %s, %s)", Db::table( 'org_units' ), $org_id, OrgUnit::ACTIVE, $now, $now );
		$id = Db::insert_id();
		Db::query( 'INSERT IGNORE INTO %i (ancestor_id, descendant_id, depth) VALUES (%d, %d, 0)', Db::table( 'org_unit_paths' ), $id, $id );
		Db::query( 'INSERT IGNORE INTO %i (name) VALUES (%s)', Db::table( 'locks' ), Lock::ORG_TREE . $org_id );
		Services::org_unit_repo()->forget( $org_id );
		return new OrgUnit( $id, $org_id, 0, 0, 0, '', '', null, OrgUnit::ACTIVE );
	}

	public function rename( int $unit_id, string $name, Actor $actor, ?string $address = null ): OrgUnit {
		$old = $this->existing( $unit_id );
		Authorize::unit_write( $actor, $old->org_id, $unit_id );
		$name    = self::name( $name );
		$address = null === $address ? null : self::address( $address );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		$org_id = $old->org_id;
		return Transaction::run(
			function () use ( $unit_id, $org_id, $name, $address, $actor, $old ): OrgUnit {
			self::tree_lock( $org_id );
				$row = self::row_locked( $unit_id );
				if ( null === $row || $org_id !== $row->org_id ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$address = $address ?? $row->address;
				if ( $row->name === $name && $row->address === $address ) {
					$unit = $row;
				} else {
					Db::query( 'UPDATE %i SET name = %s, address = %s, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), $name, $address, Transaction::now(), $unit_id );
					( new EventWriter() )->record( new Event( Verb::UNIT_UPDATED, $actor, 0, 0, 0, $org_id, 0, 1.0, $unit_id ) );
					self::after_write( $org_id, $unit_id, 'renamed', $actor );
					$unit = new OrgUnit( $unit_id, $org_id, $row->parent_id, $row->depth, $row->position, $name, $address, $row->seat_limit, $row->state, $row->type_id );
				}
				Transaction::after_commit(
					static function () use ( $unit, $old ): void {
						Services::strings()->register( TextObject::LOCATION, $unit->id, $unit->name, '', $old->name );
						Services::strings()->register( TextObject::LOCATION, $unit->id, $unit->address, 'address', $old->address );
					}
				);
				return $unit;
			}
		);
	}

	public function set_seat_limit( int $unit_id, ?int $limit, Actor $actor ): OrgUnit {
		$old = $this->existing( $unit_id );
		Authorize::unit_write( $actor, $old->org_id, $old->is_root() ? $unit_id : $old->parent_id );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		if ( null !== $limit && $limit < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
		}
		$org_id = $old->org_id;
		return Transaction::run(
			function () use ( $unit_id, $org_id, $limit, $actor ): OrgUnit {
			self::tree_lock( $org_id );
				$row = self::row_locked( $unit_id );
				if ( null === $row || $org_id !== $row->org_id ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( null !== $limit && ! UnitLabels::allows_unit( self::org( $org_id ), $row, Level::ALLOWS_WALLET ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'level' ) );
				}
				if ( $row->seat_limit === $limit ) {
					return $row;
				}
				if ( null !== $limit ) {
					self::assert_pool_fits( $row->parent_id, $unit_id, $limit );
				}
				if ( null === $limit ) {
					Db::query( 'UPDATE %i SET seat_limit = NULL, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), Transaction::now(), $unit_id );
				} else {
					Db::query( 'UPDATE %i SET seat_limit = %d, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), $limit, Transaction::now(), $unit_id );
				}
				( new EventWriter() )->record( new Event( Verb::UNIT_UPDATED, $actor, 0, 0, 0, $org_id, 0, 2.0, $unit_id ) );
				self::after_write( $org_id, $unit_id, 'pool', $actor );
				return new OrgUnit( $unit_id, $org_id, $row->parent_id, $row->depth, $row->position, $row->name, $row->address, $limit, $row->state, $row->type_id );
			}
		);
	}

	public function move( int $unit_id, int $parent_id, int $position, Actor $actor, int $type_id = 0 ): OrgUnit {
		$old = $this->existing( $unit_id );
		Authorize::unit_write( $actor, $old->org_id, $old->is_root() ? $unit_id : $old->parent_id );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		$target = Services::org_unit_repo()->get( $parent_id );
		if ( null === $target || $target->org_id !== $old->org_id ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
		}
		Authorize::unit_write( $actor, $old->org_id, $parent_id );
		$org_id = $old->org_id;
		return Transaction::run(
			function () use ( $unit_id, $parent_id, $position, $org_id, $actor, $type_id ): OrgUnit {
			self::tree_lock( $org_id );
				$node = self::row_locked( $unit_id );
				if ( null === $node || $org_id !== $node->org_id || ! $node->is_active() ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $parent_id === $unit_id ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
				}
				$parent = self::row_locked( $parent_id );
				if ( null === $parent || $org_id !== $parent->org_id || ! $parent->is_active() ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent' ) );
				}
				if ( null !== Db::value( 'SELECT depth FROM %i WHERE ancestor_id = %d AND descendant_id = %d FOR UPDATE', Db::table( 'org_unit_paths' ), $unit_id, $parent_id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cycle' ) );
				}
				$below = (int) Db::value( 'SELECT COALESCE(MAX(depth), 0) FROM %i WHERE ancestor_id = %d FOR UPDATE', Db::table( 'org_unit_paths' ), $unit_id );
				$depth = $parent->depth + 1;
				if ( $depth + $below > min( self::MAX_DEPTH, self::settings( $org_id )->max_depth() ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'depth' ) );
				}
				$now_settings = self::settings( $org_id );
				Levels::assert_move_fits( $org_id, $now_settings, $unit_id, $node->depth, $below, $depth - $node->depth );
				if ( $parent_id !== $node->parent_id ) {
					self::assert_move_fits( $org_id, $unit_id, $parent_id, $now_settings->multi_unit );
				}
				$retyped = false;
				if ( $type_id > 0 && $type_id !== $node->type_id ) {
					$org = self::org( $org_id );
					if ( $org->settings->type_mode() ) {
						$type    = $org->settings->type( $type_id );
						$allowed = array_map( static fn( UnitType $t ): int => $t->id, UnitLabels::child_types( $org, $parent ) );
						if ( null === $type || ! in_array( $type_id, $allowed, true ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
						}
						self::assert_retype( $org_id, $node, $type );
						Db::query( 'UPDATE %i SET type_id = %d, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), $type_id, Transaction::now(), $unit_id );
						( new EventWriter() )->record( new Event( Verb::UNIT_UPDATED, $actor, 0, 0, 0, $org_id, 0, 5.0, $unit_id ) );
						self::after_write( $org_id, $unit_id, 'typed', $actor );
						$node    = new OrgUnit( $node->id, $node->org_id, $node->parent_id, $node->depth, $node->position, $node->name, $node->address, $node->seat_limit, $node->state, $type_id );
						$retyped = true;
					}
				}
				self::assert_type_fits( $org_id, $node, $parent );
				$old_parent   = $node->parent_id;
				$old_position = $node->position;
				if ( ! $this->move_locked( $node, $parent, $position ) ) {
					return $retyped ? ( self::row_locked( $unit_id ) ?? $node ) : $node;
				}
				( new EventWriter() )->record( new Event( Verb::UNIT_MOVED, $actor, 0, 0, $old_parent, $org_id, $old_position, (float) $parent_id, $unit_id ) );
				self::after_write( $org_id, $unit_id, 'moved', $actor );
				$fresh = self::row_locked( $unit_id );
				return null === $fresh ? $node : $fresh;
			}
		);
	}

	public function reorder( int $parent_id, array $ids, Actor $actor ): void {
		$parent = $this->existing( $parent_id );
		Authorize::unit_write( $actor, $parent->org_id, $parent_id );
		$ids    = array_values( array_map( 'intval', $ids ) );
		$org_id = $parent->org_id;
		Transaction::run(
			function () use ( $parent_id, $ids, $org_id, $actor ): void {
			self::tree_lock( $org_id );
				$current = array();
				foreach ( Db::rows( 'SELECT id, position FROM %i WHERE parent_id = %d AND state = %d ORDER BY id FOR UPDATE', Db::table( 'org_units' ), $parent_id, OrgUnit::ACTIVE ) as $row ) {
					$current[ (int) $row['id'] ] = (int) $row['position'];
				}
				$sorted = $ids;
				sort( $sorted );
				$have = array_keys( $current );
				sort( $have );
				if ( count( $ids ) !== count( array_unique( $ids ) ) || $sorted !== $have ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
				}
				$changed = false;
				foreach ( $ids as $i => $id ) {
					if ( $current[ $id ] !== $i + 1 ) {
						Db::query( 'UPDATE %i SET position = %d WHERE id = %d', Db::table( 'org_units' ), $i + 1, $id );
						$changed = true;
					}
				}
				if ( $changed ) {
					( new EventWriter() )->record( new Event( Verb::UNIT_REORDERED, $actor, 0, 0, 0, $org_id, 0, null, $parent_id ) );
					self::after_write( $org_id, $parent_id, 'reordered', $actor );
				}
			}
		);
	}

	public function archive( int $unit_id, Actor $actor, ?array &$receipt = null ): int {
		$want = func_num_args() >= 3;
		$old  = $this->existing( $unit_id );
		Authorize::unit_write( $actor, $old->org_id, $old->is_root() ? $unit_id : $old->parent_id );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		$org_id = $old->org_id;
		$moved  = (int) Transaction::run(
			function () use ( $unit_id, $org_id, $actor, $want, &$receipt ): int {
			self::tree_lock( $org_id );
				$row = self::row_locked( $unit_id );
				if ( null === $row || $org_id !== $row->org_id ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( null !== Db::value( 'SELECT id FROM %i WHERE parent_id = %d AND state = %d LIMIT 1 FOR UPDATE', Db::table( 'org_units' ), $unit_id, OrgUnit::ACTIVE ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'has_children' ) );
				}
				$target   = 0;
				$org      = self::org( $org_id );
				$settings = $org->settings;
				foreach ( Db::rows( 'SELECT u.id, u.depth, u.org_id, u.parent_id, u.position, u.name, u.address, u.seat_limit, u.state, u.type_id FROM %i p JOIN %i u ON u.id = p.ancestor_id WHERE p.descendant_id = %d AND p.depth > 0 ORDER BY p.depth FOR UPDATE', Db::table( 'org_unit_paths' ), Db::table( 'org_units' ), $unit_id ) as $ancestor ) {
					$depth = (int) $ancestor['depth'];
					if ( 0 === $depth ) {
						break;
					}
					if ( UnitLabels::allows_unit( $org, OrgUnit::from_row( $ancestor ), Level::ALLOWS_MEMBERS ) ) {
						$target = (int) $ancestor['id'];
						break;
					}
				}
				$candidates = $settings->multi_unit ? Services::placement_repo()->members_with_extras_at( $org_id, $unit_id ) : array();
				if ( array() !== $candidates ) {
					Services::people()->lock_many( $candidates );
				}
				$current = array();
				$former  = array();
				foreach ( Db::rows( '(SELECT user_id, 1 AS rl_current FROM %i WHERE org_id = %d AND left_at IS NULL AND location_id = %d ORDER BY user_id FOR UPDATE) UNION ALL (SELECT user_id, 0 FROM %i WHERE org_id = %d AND left_at IS NOT NULL AND location_id = %d /* history rows: no learner write */)', Db::table( 'org_members' ), $org_id, $unit_id, Db::table( 'org_members' ), $org_id, $unit_id ) as $r ) {
					if ( 1 === (int) $r['rl_current'] ) {
						$current[] = (int) $r['user_id'];
					} else {
						$former[] = (int) $r['user_id'];
					}
				}
				sort( $current );
				sort( $former );
				$members = array_merge( $current, $former );
				sort( $members );
				$promote  = array();
				$at_unit  = array();
				$placed   = array();
				$p_events = array();
				$stats    = null;
				if ( $settings->multi_unit ) {
					$repo = Services::placement_repo();
					foreach ( $repo->rows_of_users_locked( $org_id, $current ) as $user_id => $rows ) {
						$promote[ (int) $user_id ] = $rows[0];
					}
					$late = array_values( array_diff( array_keys( $promote ), $candidates ) );
					if ( array() !== $late ) {
						Services::people()->lock_many( $late );
					}
					$stats   = UnitStats::begin( $org_id, array_keys( $promote ) );
					$at_unit = $repo->rows_at_unit_locked( $unit_id );
					foreach ( $promote as $user_id => $extra ) {
						Db::query( 'UPDATE %i SET location_id = %d WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $extra->unit_id, $org_id, $user_id );
						$p_events[]                    = new Event( Verb::MEMBER_PLACED, $actor, $user_id, 0, 0, $org_id, 0, 0.0, $unit_id );
						$p_events[]                    = new Event( Verb::MEMBER_PLACED, $actor, $user_id, 0, 0, $org_id, 0, 2.0, $extra->unit_id );
						$placed[ $user_id ]['ended'][] = $unit_id;
						$placed[ $user_id ]['primary'] = $extra->unit_id;
					}
					foreach ( $at_unit as $extra ) {
						$p_events[]                           = new Event( Verb::MEMBER_PLACED, $actor, $extra->user_id, 0, 0, $org_id, 0, 0.0, $unit_id );
						$placed[ $extra->user_id ]['ended'][] = $unit_id;
					}
					$repo->end_rows( array_merge( array_map( static fn( Placement $p ): int => $p->id, array_values( $promote ) ), array_map( static fn( Placement $p ): int => $p->id, $at_unit ) ), $actor );
				}
				if ( null !== $stats ) {
					UnitStats::finish( $stats );
				}
				if ( count( $promote ) < count( $current ) ) {
					if ( $target > 0 ) {
						Db::query( 'UPDATE %i SET location_id = %d WHERE org_id = %d AND left_at IS NULL AND location_id = %d', Db::table( 'org_members' ), $target, $org_id, $unit_id );
					} else {
						Db::query( 'UPDATE %i SET location_id = NULL WHERE org_id = %d AND left_at IS NULL AND location_id = %d', Db::table( 'org_members' ), $org_id, $unit_id );
					}
					UnitStats::move_unit( $org_id, $unit_id, $target );
				}
				if ( array() !== $former ) {
					if ( $target > 0 ) {
						Db::query( 'UPDATE %i SET location_id = %d WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $former ), '%d' ) ) . ') AND left_at IS NOT NULL AND location_id = %d', array_merge( array( Db::table( 'org_members' ), $target, $org_id ), $former, array( $unit_id ) ) );
					} else {
						Db::query( 'UPDATE %i SET location_id = NULL WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $former ), '%d' ) ) . ') AND left_at IS NOT NULL AND location_id = %d', array_merge( array( Db::table( 'org_members' ), $org_id ), $former, array( $unit_id ) ) );
					}
				}
				$events = array();
				if ( $row->is_active() ) {
					Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), OrgUnit::ARCHIVED, Transaction::now(), $unit_id );
					$events[] = new Event( Verb::UNIT_ARCHIVED, $actor, 0, 0, 0, $org_id, 0, (float) count( $members ), $unit_id );
				}
				foreach ( $members as $user_id ) {
					$events[] = new Event( Verb::MEMBER_UPDATED, $actor, $user_id, 0, 0, $org_id, 0, 2.0 );
				}
				( new EventWriter() )->record( ...$events, ...$p_events );
				if ( array() !== $placed ) {
					self::placements_changed( $org_id, $placed, $actor );
				}
				$revoked = Services::role_assignments()->open_rows_locked( 'unit_id', $unit_id );
				if ( $want ) {
					$receipt = self::receipt( $row, $members, $target, $promote, $at_unit, $revoked );
				}
				Services::role_assignments()->revoke_rows_in_tx( $revoked, $actor );
				self::after_write( $org_id, $unit_id, 'archived', $actor );
				return count( $members );
			}
		);
		Services::member_repo()->forget_all();
		return $moved;
	}

	public const MAX_CASCADE = 100;

	public function archive_cascade( int $unit_id, Actor $actor, int $cap = self::MAX_CASCADE, ?array &$receipts = null ): int {
		$old = $this->existing( $unit_id );
		Authorize::unit_write( $actor, $old->org_id, $old->is_root() ? $unit_id : $old->parent_id );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		$org_id = $old->org_id;
		return (int) Transaction::run(
			function () use ( $unit_id, $org_id, $actor, $cap, &$receipts ): int {
			self::tree_lock( $org_id );
				$ids = array_map( 'intval', Db::col( 'SELECT u.id FROM %i p JOIN %i u ON u.id = p.descendant_id WHERE p.ancestor_id = %d AND u.org_id = %d AND u.state = %d ORDER BY u.depth DESC, u.position DESC, u.id DESC FOR UPDATE', Db::table( 'org_unit_paths' ), Db::table( 'org_units' ), $unit_id, $org_id, OrgUnit::ACTIVE ) );
				if ( count( $ids ) > $cap ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason' => 'cascade_too_big',
							'count'  => count( $ids ),
						)
					);
				}
				if ( array() === $ids ) {
					$ids = array( $unit_id );
				}
				$moved    = 0;
				$receipts = array();
				foreach ( $ids as $id ) {
					$one        = null;
					$moved     += $this->archive( $id, $actor, $one );
					$receipts[] = $one;
				}
				return $moved;
			}
		);
	}

	public function unarchive( array $receipts, Actor $actor ): array {
		$first = is_array( $receipts[0] ?? null ) ? (int) ( $receipts[0]['unit_id'] ?? 0 ) : 0;
		$unit  = $this->existing( $first );
		$org   = $unit->org_id;
		return Transaction::run(
			function () use ( $receipts, $actor, $org ): array {
				self::tree_lock( $org );
				$skipped = array(
					'members'     => 0,
					'placements'  => 0,
					'assignments' => 0,
					'reasons'     => array(),
				);
				$units   = array();
				foreach ( array_reverse( array_values( $receipts ) ) as $r ) {
					$unit_id = (int) ( $r['unit_id'] ?? 0 );
					$type_id = (int) ( $r['type_id'] ?? 0 );
					$back    = $this->restore( $unit_id, $actor, self::org( $org )->settings->type_mode() ? $type_id : 0 );
					if ( $back->org_id !== $org ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					$rank = (int) ( $r['position'] ?? 0 );
					if ( $rank > 0 ) {
						$this->move( $unit_id, $back->parent_id, $rank, $actor );
					}
					$units[] = $unit_id;
					self::members_back( $org, $unit_id, (array) ( $r['moved'] ?? array() ), $actor, $skipped );
					foreach ( (array) ( $r['ended_placements'] ?? array() ) as $line ) {
						try {
							Services::placements()->add( $org, (int) ( $line['user_id'] ?? 0 ), (int) ( $line['unit_id'] ?? 0 ), $actor );
						} catch ( DomainError $e ) {
							++$skipped['placements'];
							$skipped['reasons'][] = self::skip_reason( $e );
						}
					}
					foreach ( (array) ( $r['revoked'] ?? array() ) as $line ) {
						try {
							Services::role_assignments()->assign( $org, (int) ( $line['user_id'] ?? 0 ), $unit_id, (int) ( $line['roles'] ?? 0 ), $actor, isset( $line['starts_on'] ) ? (string) $line['starts_on'] : null, isset( $line['ends_on'] ) ? (string) $line['ends_on'] : null );
						} catch ( DomainError $e ) {
							++$skipped['assignments'];
							$skipped['reasons'][] = self::skip_reason( $e );
						}
					}
				}
				$skipped['reasons'] = array_values( array_unique( $skipped['reasons'] ) );
				Services::member_repo()->forget_all();
				return array(
					'units'   => $units,
					'skipped' => $skipped,
				);
			}
		);
	}

	private static function receipt( OrgUnit $row, array $members, int $target, array $promote, array $at_unit, array $revoked ): array {
		$rank = 0;
		if ( $row->is_active() ) {
			$siblings = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d AND ( state = %d OR id = %d ) ORDER BY position, id FOR UPDATE', Db::table( 'org_units' ), $row->parent_id, OrgUnit::ACTIVE, $row->id ) );
			$found    = array_search( $row->id, $siblings, true );
			$rank     = false === $found ? 0 : (int) $found + 1;
		}
		$moved = array();
		foreach ( $members as $user_id ) {
			$to      = isset( $promote[ $user_id ] ) ? $promote[ $user_id ]->unit_id : ( $target > 0 ? $target : null );
			$moved[] = array(
				'user_id' => (int) $user_id,
				'from'    => $row->id,
				'to'      => $to,
				'primary' => true,
			);
		}
		$ended = array();
		foreach ( $promote as $user_id => $extra ) {
			$ended[] = array(
				'user_id' => (int) $user_id,
				'unit_id' => $extra->unit_id,
			);
		}
		foreach ( $at_unit as $extra ) {
			$ended[] = array(
				'user_id' => $extra->user_id,
				'unit_id' => $row->id,
			);
		}
		$roles = array();
		foreach ( $revoked as $assignment ) {
			$roles[] = array(
				'assignment_id' => (int) $assignment['id'],
				'user_id'       => (int) $assignment['user_id'],
				'roles'         => (int) $assignment['roles'],
				'starts_on'     => null === $assignment['starts_on'] || '' === (string) $assignment['starts_on'] ? null : (string) $assignment['starts_on'],
				'ends_on'       => null === $assignment['ends_on'] || '' === (string) $assignment['ends_on'] ? null : (string) $assignment['ends_on'],
			);
		}
		return array(
			'unit_id'          => $row->id,
			'parent_id'        => $row->parent_id,
			'position'         => $rank,
			'type_id'          => $row->type_id,
			'moved'            => $moved,
			'ended_placements' => $ended,
			'revoked'          => $roles,
		);
	}

	private static function members_back( int $org_id, int $unit_id, array $moved, Actor $actor, array &$skipped ): void {
		$groups = array();
		foreach ( $moved as $line ) {
			$user = (int) ( $line['user_id'] ?? 0 );
			if ( $user > 0 && (int) ( $line['from'] ?? 0 ) === $unit_id ) {
				$groups[ (int) ( $line['to'] ?? 0 ) ][] = $user;
			}
		}
		if ( array() === $groups ) {
			return;
		}
		$users = array_merge( ...array_values( $groups ) );
		Services::people()->lock_many( $users );
		$now = array();
		foreach ( Db::rows( 'SELECT user_id, COALESCE(location_id, 0) AS rl_unit, roles FROM %i WHERE org_id = %d AND left_at IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') ORDER BY user_id FOR UPDATE', array_merge( array( Db::table( 'org_members' ), $org_id ), $users ) ) as $row ) {
			$now[ (int) $row['user_id'] ] = array( (int) $row['rl_unit'], (int) $row['roles'] );
		}
		$pools  = array();
		$around = array();
		foreach ( Db::rows( 'SELECT u.id, u.seat_limit FROM %i p JOIN %i u ON u.id = p.ancestor_id WHERE p.descendant_id = %d AND u.seat_limit IS NOT NULL AND u.state = %d ORDER BY p.depth FOR UPDATE', Db::table( 'org_unit_paths' ), Db::table( 'org_units' ), $unit_id, OrgUnit::ACTIVE ) as $row ) {
			$pools[ (int) $row['id'] ] = (int) $row['seat_limit'];
		}
		$events = array();
		foreach ( $groups as $to => $members ) {
			$back = array();
			foreach ( $members as $user ) {
				if ( isset( $now[ $user ] ) && $now[ $user ][0] === $to ) {
					$back[] = $user;
					continue;
				}
				++$skipped['members'];
				$skipped['reasons'][] = 'moved_since';
			}
			if ( array() === $back ) {
				continue;
			}
			if ( array() !== $pools ) {
				$around[ $to ] = $around[ $to ] ?? ( $to > 0 ? array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d /* stable under tree lock */', Db::table( 'org_unit_paths' ), $to ) ) : array() );
				$enter         = array_diff_key( $pools, array_flip( $around[ $to ] ) );
				$learners      = count( array_filter( $back, static fn( int $u ): bool => ( $now[ $u ][1] & MemberRole::LEARNER->value ) !== 0 ) );
				$taken         = array() === $enter || 0 === $learners ? array() : MemberService::pool_learners( $org_id, array_keys( $enter ), 0, true );
				$full          = false;
				foreach ( $learners > 0 ? $enter : array() as $pool => $seats ) {
					$full = $full || ( $taken[ $pool ] ?? 0 ) + $learners > $seats;
				}
				if ( $full ) {
					$skipped['members']  += count( $back );
					$skipped['reasons'][] = 'unit_seats';
					continue;
				}
			}
			UnitStats::track(
				$org_id,
				$back,
				static fn() => $to > 0
					? Db::query( 'UPDATE %i SET location_id = %d WHERE org_id = %d AND location_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $back ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_members' ), $unit_id, $org_id, $to ), $back ) )
					: Db::query( 'UPDATE %i SET location_id = %d WHERE org_id = %d AND location_id IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $back ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_members' ), $unit_id, $org_id ), $back ) )
			);
			foreach ( $back as $user ) {
				$events[] = new Event( Verb::MEMBER_UPDATED, $actor, $user, 0, 0, $org_id, 0, 2.0 );
			}
		}
		if ( array() !== $events ) {
			( new EventWriter() )->record( ...$events );
			$users = array_map( static fn( Event $e ): int => $e->user_id, $events );
			Transaction::after_commit(
				static function () use ( $users ): void {
					foreach ( $users as $user ) {
						OrgScope::forget( $user );
					}
				}
			);
		}
	}

	private static function skip_reason( DomainError $e ): string {
		$reason = $e->data['reason'] ?? null;
		return is_string( $reason ) && '' !== $reason ? sanitize_key( $reason ) : sanitize_key( str_replace( 'rooster_lms_', '', $e->error->value ) );
	}

	public function restore( int $unit_id, Actor $actor, int $type_id = 0 ): OrgUnit {
		$old = $this->existing( $unit_id );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		Authorize::unit_write( $actor, $old->org_id, $old->parent_id );
		$org_id = $old->org_id;
		$unit   = Transaction::run(
			function () use ( $unit_id, $org_id, $actor, $type_id ): OrgUnit {
			self::tree_lock( $org_id );
				$row = self::row_locked( $unit_id );
				if ( null === $row || $org_id !== $row->org_id ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $row->is_active() ) {
					return $row;
				}
				$org = Db::row( 'SELECT status FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
				$open = null !== $org && ( OrgStatus::ACTIVE->value === (int) $org['status'] || ( OrgStatus::PENDING->value === (int) $org['status'] && OrgScope::pending_admitted( $org_id ) ) );
				if ( ! $open ) {
					DomainError::raise( ErrorCode::ORG_NOT_ACTIVE );
				}
				$parent = self::row_locked( $row->parent_id );
				if ( null === $parent || $org_id !== $parent->org_id || ! $parent->is_active() ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'parent_archived' ) );
				}
				$org_now = self::org( $org_id );
				$retype  = false;
				if ( $org_now->settings->type_mode() ) {
					$allowed = array_map( static fn( UnitType $t ): int => $t->id, UnitLabels::child_types( $org_now, $parent ) );
					if ( $row->depth > self::MAX_DEPTH ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'depth' ) );
					}
					if ( $type_id > 0 && $type_id !== $row->type_id ) {
						if ( ! in_array( $type_id, $allowed, true ) ) {
							DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
						}
						$row    = new OrgUnit( $row->id, $row->org_id, $row->parent_id, $row->depth, $row->position, $row->name, $row->address, $row->seat_limit, $row->state, $type_id );
						$retype = true;
					} elseif ( ! in_array( $row->type_id, $allowed, true ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
					}
				} elseif ( $row->depth > self::MAX_DEPTH || null === $org_now->settings->level( $row->depth ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'depth' ) );
				}
				if ( null !== $row->seat_limit ) {
					if ( ! UnitLabels::allows_unit( $org_now, $row, Level::ALLOWS_WALLET ) ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'level' ) );
					}
					self::assert_pool_fits( $parent->id, $unit_id, $row->seat_limit );
				}
				$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i WHERE parent_id = %d AND state = %d FOR UPDATE', Db::table( 'org_units' ), $parent->id, OrgUnit::ACTIVE ) + 1;
				if ( $retype ) {
					Db::query( 'UPDATE %i SET state = %d, position = %d, type_id = %d, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), OrgUnit::ACTIVE, $position, $row->type_id, Transaction::now(), $unit_id );
				} else {
					Db::query( 'UPDATE %i SET state = %d, position = %d, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), OrgUnit::ACTIVE, $position, Transaction::now(), $unit_id );
				}
				( new EventWriter() )->record( new Event( Verb::UNIT_UPDATED, $actor, 0, 0, 0, $org_id, 0, 3.0, $unit_id ) );
				self::after_write( $org_id, $unit_id, 'restored', $actor );
				return new OrgUnit( $row->id, $org_id, $row->parent_id, $row->depth, $position, $row->name, $row->address, $row->seat_limit, OrgUnit::ACTIVE, $row->type_id );
			}
		);
		Services::member_repo()->forget_all();
		return $unit;
	}

	public static function restore_types( Org $org, OrgUnit $unit, ?OrgUnit $above ): array {
		if ( ! $org->settings->type_mode() || null === $above || ! $above->is_active() ) {
			return array();
		}
		$allowed = UnitLabels::child_types( $org, $above );
		foreach ( $allowed as $type ) {
			if ( $type->id === $unit->type_id ) {
				return array();
			}
		}
		return array_values( $allowed );
	}

	public function delete( int $unit_id, Actor $actor ): void {
		$old = $this->existing( $unit_id );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		Authorize::unit_delete( $actor, $old->org_id, $old->parent_id );
		$org_id = $old->org_id;
		Transaction::run(
			function () use ( $unit_id, $org_id, $actor ): void {
			self::tree_lock( $org_id );
				$row = self::row_locked( $unit_id );
				if ( null === $row || $org_id !== $row->org_id || $unit_id <= 0 ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $row->is_root() ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
				}
				$children = (int) Db::value( 'SELECT /* stable under tree lock */ COUNT(*) FROM %i WHERE parent_id = %d', Db::table( 'org_units' ), $unit_id );
				$members  = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND location_id = %d LOCK IN SHARE MODE', Db::table( 'org_members' ), $org_id, $unit_id );
				$members  += Services::placement_repo()->uses_at_unit_locked( $unit_id );
				$roles     = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE unit_id = %d LOCK IN SHARE MODE', Db::table( 'role_assignments' ), $unit_id );
				$cohorts   = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND unit_id = %d LOCK IN SHARE MODE', Db::table( 'cohorts' ), $org_id, $unit_id );
				$offerings = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND unit_id = %d LOCK IN SHARE MODE', Db::table( 'offerings' ), $org_id, $unit_id );
				$venues    = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_location_id = %d LOCK IN SHARE MODE', Db::table( 'venues' ), $unit_id );
				Uses::refuse(
					$row->name,
					Uses::of(
						Uses::ORG_UNIT,
						$unit_id,
						array(
							/* translators: %s: number of units below it, in any state. */
							Uses::line( sprintf( _n( 'has %s unit below it', 'has %s units below it', $children, 'rooster-lms' ), number_format_i18n( $children ) ), $children ),
							/* translators: %s: number of members, current or former. */
							Uses::line( sprintf( _n( 'is the place of %s member', 'is the place of %s members', $members, 'rooster-lms' ), number_format_i18n( $members ) ), $members ),
							/* translators: %s: number of role assignments, current or past. */
							Uses::line( sprintf( _n( 'has %s role assignment', 'has %s role assignments', $roles, 'rooster-lms' ), number_format_i18n( $roles ) ), $roles ),
							/* translators: %s: number of cohorts. */
							Uses::line( sprintf( _n( 'has %s cohort', 'has %s cohorts', $cohorts, 'rooster-lms' ), number_format_i18n( $cohorts ) ), $cohorts ),
							/* translators: %s: number of offerings. */
							Uses::line( sprintf( _n( 'has %s offering', 'has %s offerings', $offerings, 'rooster-lms' ), number_format_i18n( $offerings ) ), $offerings ),
							/* translators: %s: number of venues. */
							Uses::line( sprintf( _n( 'is linked to %s venue', 'is linked to %s venues', $venues, 'rooster-lms' ), number_format_i18n( $venues ) ), $venues ),
						)
					)
				);
				Db::query( 'DELETE FROM %i WHERE descendant_id = %d', Db::table( 'org_unit_paths' ), $unit_id );
				Db::query( 'DELETE FROM %i WHERE ancestor_id = %d', Db::table( 'org_unit_paths' ), $unit_id );
				do {
					$gone = Db::query( 'DELETE FROM %i WHERE unit_id = %d LIMIT %d', Db::table( 'org_unit_catalogue' ), $unit_id, self::BATCH );
				} while ( $gone >= self::BATCH );
				if ( 1 === $row->depth ) {
					Db::query( 'DELETE FROM %i WHERE id = %d AND org_id = %d', Db::table( 'org_locations' ), $unit_id, $org_id );
				}
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'org_units' ), $unit_id );
				UnitStats::unit_deleted( $org_id, $unit_id );
				Uses::deleted( Uses::ORG_UNIT, $unit_id );
				( new EventWriter() )->record( new Event( Verb::UNIT_UPDATED, $actor, 0, 0, 0, $org_id, 0, 4.0, $unit_id ) );
				self::after_write( $org_id, $unit_id, 'deleted', $actor );
			}
		);
		Services::member_repo()->forget_all();
	}

	public static function within_outer( callable $work ): mixed {
		++self::$outer;
		try {
			return $work();
		} finally {
			--self::$outer;
		}
	}

	private static function tree_lock( int $org_id ): void {
		if ( self::$outer > 0 ) {
			return;
		}
		Lock::exclusive( Lock::ORG_TREE . $org_id );
	}

	private function move_locked( OrgUnit $node, OrgUnit $target, int $position ): bool {
		global $wpdb;
		$siblings  = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d AND state = %d ORDER BY position, id FOR UPDATE', Db::table( 'org_units' ), $target->id, OrgUnit::ACTIVE ) );
		$others    = array_values( array_diff( $siblings, array( $node->id ) ) );
		$index     = $position <= 0 || $position > count( $others ) + 1 ? count( $others ) : $position - 1;
		$new_order = $others;
		array_splice( $new_order, $index, 0, array( $node->id ) );
		if ( $node->parent_id === $target->id ) {
			$current = $this->positions( $siblings );
			$want    = array();
			foreach ( $new_order as $i => $id ) {
				if ( ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
					$want[ $id ] = $i + 1;
				}
			}
			if ( $siblings === $new_order && array() === $want ) {
				return false;
			}
			$this->write_positions( $want );
			return true;
		}
		$subtree = array();
		foreach ( Db::rows( 'SELECT descendant_id, depth FROM %i WHERE ancestor_id = %d FOR UPDATE', Db::table( 'org_unit_paths' ), $node->id ) as $path ) {
			$subtree[ (int) $path['descendant_id'] ] = (int) $path['depth'];
		}
		$old_ancestors = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d AND depth > 0 FOR UPDATE', Db::table( 'org_unit_paths' ), $node->id ) );
		$s_ids         = array_keys( $subtree );
		if ( array() !== $old_ancestors ) {
			Db::query(

					'DELETE FROM %i WHERE descendant_id IN (' . implode( ',', array_fill( 0, count( $s_ids ), '%d' ) ) . ') AND ancestor_id IN (' . implode( ',', array_fill( 0, count( $old_ancestors ), '%d' ) ) . ')',
					array_merge( array( Db::table( 'org_unit_paths' ) ), $s_ids, $old_ancestors )

			);
		}
		$new_ancestors = array();
		foreach ( Db::rows( 'SELECT ancestor_id, depth FROM %i WHERE descendant_id = %d FOR UPDATE', Db::table( 'org_unit_paths' ), $target->id ) as $path ) {
			$new_ancestors[ (int) $path['ancestor_id'] ] = (int) $path['depth'];
		}
		$values = array();
		foreach ( $new_ancestors as $ancestor => $a_depth ) {
			foreach ( $subtree as $descendant => $s_depth ) {
				$values[] = SqlPart::of( '(%d, %d, %d)', $ancestor, $descendant, $a_depth + $s_depth + 1 );
			}
		}
		foreach ( array_chunk( $values, 500 ) as $chunk ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (ancestor_id, descendant_id, depth) VALUES ', Db::table( 'org_unit_paths' ) )->add( SqlPart::join( ', ', $chunk ) ) );
		}
		Db::query( 'UPDATE %i SET parent_id = %d, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), $target->id, Transaction::now(), $node->id );
		Db::query(

				'UPDATE %i u JOIN %i p ON p.descendant_id = u.id AND p.ancestor_id = %d SET u.depth = %d + p.depth',
				Db::table( 'org_units' ),
				Db::table( 'org_unit_paths' ),
				$node->id,
				$target->depth + 1

		);
		$old_group = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE parent_id = %d AND state = %d AND id <> %d ORDER BY position, id FOR UPDATE', Db::table( 'org_units' ), $node->parent_id, OrgUnit::ACTIVE, $node->id ) );
		$current   = $this->positions( array_merge( $old_group, $new_order ) );
		$want      = array();
		foreach ( $old_group as $i => $id ) {
			if ( ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
				$want[ $id ] = $i + 1;
			}
		}
		foreach ( $new_order as $i => $id ) {
			if ( $id === $node->id || ( $current[ $id ] ?? 0 ) !== $i + 1 ) {
				$want[ $id ] = $i + 1;
			}
		}
		$this->write_positions( $want );
		return true;
	}

	private static function assert_pool_fits( int $above_of, ?int $below_of, int $seats ): void {
		$above = Db::row( 'SELECT u.id, u.seat_limit FROM %i p JOIN %i u ON u.id = p.ancestor_id WHERE p.descendant_id = %d AND u.seat_limit IS NOT NULL AND u.state = %d ORDER BY p.depth LIMIT 1 FOR UPDATE', Db::table( 'org_unit_paths' ), Db::table( 'org_units' ), $above_of, OrgUnit::ACTIVE );
		if ( null !== $above && $seats > (int) $above['seat_limit'] ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'pool',
					'unit_id' => (int) $above['id'],
				)
			);
		}
		if ( null === $below_of ) {
			return;
		}
		$below = Db::row( 'SELECT u.id, u.seat_limit FROM %i p JOIN %i u ON u.id = p.descendant_id WHERE p.ancestor_id = %d AND p.depth > 0 AND u.seat_limit IS NOT NULL AND u.state = %d ORDER BY u.seat_limit DESC, p.depth, u.id LIMIT 1 FOR UPDATE', Db::table( 'org_unit_paths' ), Db::table( 'org_units' ), $below_of, OrgUnit::ACTIVE );
		if ( null !== $below && (int) $below['seat_limit'] > $seats ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'pool',
					'unit_id' => (int) $below['id'],
				)
			);
		}
	}

	private static function assert_move_fits( int $org_id, int $unit_id, int $parent_id, bool $multi = false ): void {
		$paths = Db::table( 'org_unit_paths' );
		$table = Db::table( 'org_units' );
		$pools = array();
		foreach ( Db::rows( 'SELECT u.id, u.seat_limit FROM %i p JOIN %i u ON u.id = p.ancestor_id WHERE p.descendant_id = %d AND u.seat_limit IS NOT NULL AND u.state = %d ORDER BY p.depth FOR UPDATE', $paths, $table, $parent_id, OrgUnit::ACTIVE ) as $row ) {
			$pools[ (int) $row['id'] ] = (int) $row['seat_limit'];
		}
		if ( array() === $pools ) {
			return;
		}
		$nearest = (int) array_key_first( $pools );
		$inner   = Db::value( 'SELECT MAX(u.seat_limit) FROM %i p JOIN %i u ON u.id = p.descendant_id WHERE p.ancestor_id = %d AND u.state = %d /* stable under tree lock */', $paths, $table, $unit_id, OrgUnit::ACTIVE );
		if ( null !== $inner && (int) $inner > $pools[ $nearest ] ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'pool',
					'unit_id' => $nearest,
				)
			);
		}
		$around = array_map( 'intval', Db::col( 'SELECT ancestor_id FROM %i WHERE descendant_id = %d AND depth > 0 /* stable under tree lock */', $paths, $unit_id ) );
		$enter  = array_diff_key( $pools, array_flip( $around ) );
		if ( array() === $enter ) {
			return;
		}
		if ( $multi ) {
			$moving = MemberService::pool_members( $org_id, array( $unit_id ), 0 )[ $unit_id ] ?? array();
			if ( array() === $moving ) {
				return;
			}
			$inside = MemberService::pool_members( $org_id, array_keys( $enter ), 0 );
			foreach ( $enter as $pool => $seats ) {
				if ( count( ( $inside[ $pool ] ?? array() ) + $moving ) > $seats ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason'  => 'unit_seats',
							'unit_id' => $pool,
						)
					);
				}
			}
			return;
		}
		$moving = (int) Db::value(

				'SELECT COUNT(*) FROM %i m JOIN %i p ON p.descendant_id = m.location_id AND p.ancestor_id = %d WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 LOCK IN SHARE MODE',
				Db::table( 'org_members' ),
				$paths,
				$unit_id,
				$org_id,
				MemberRole::LEARNER->value

		);
		if ( 0 === $moving ) {
			return;
		}
		$taken = MemberService::pool_learners( $org_id, array_keys( $enter ), 0, true );
		foreach ( $enter as $pool => $seats ) {
			if ( ( $taken[ $pool ] ?? 0 ) + $moving > $seats ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'  => 'unit_seats',
						'unit_id' => $pool,
					)
				);
			}
		}
	}

	private static function placements_changed( int $org_id, array $placed, Actor $actor ): void {
		Transaction::after_commit(
			static function () use ( $org_id, $placed, $actor ): void {
				foreach ( $placed as $user_id => $what ) {
					Services::placement_repo()->forget( (int) $user_id );
					if ( isset( $what['primary'] ) ) {
						OrgScope::forget( (int) $user_id );
						do_action( 'rooster_lms_member_updated', $org_id, (int) $user_id, array( 'location_id' => (int) $what['primary'] ), $actor->user_id );
					}
					do_action( 'rooster_lms_member_placements_changed', $org_id, (int) $user_id, array(), array_values( array_unique( $what['ended'] ?? array() ) ), $actor->user_id );
				}
			}
		);
	}

	private function positions( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, position FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'org_units' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['position'];
		}
		return $out;
	}

	private function write_positions( array $want ): void {
		foreach ( $want as $id => $position ) {
			Db::query( 'UPDATE %i SET position = %d WHERE id = %d', Db::table( 'org_units' ), $position, $id );
		}
	}

	private static function row_locked( int $unit_id ): ?OrgUnit {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'org_units' ), $unit_id );
		return null === $row ? null : OrgUnit::from_row( $row );
	}

	private static function settings( int $org_id ): OrgSettings {
		return self::org( $org_id )->settings;
	}

	private static function assert_type_fits( int $org_id, OrgUnit $node, OrgUnit $new_parent ): void {
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org || ! $org->settings->type_mode() ) {
			return;
		}
		$allowed = array_map( static fn( UnitType $t ): int => $t->id, UnitLabels::child_types( $org, $new_parent ) );
		if ( ! in_array( $node->type_id, $allowed, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
		}
	}

	public function set_type( int $unit_id, int $type_id, Actor $actor ): OrgUnit {
		$old = $this->existing( $unit_id );
		if ( $old->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		Authorize::unit_write( $actor, $old->org_id, $old->parent_id );
		$org_id = $old->org_id;
		return Transaction::run(
			function () use ( $unit_id, $type_id, $org_id, $actor ): OrgUnit {
			self::tree_lock( $org_id );
				$row = self::row_locked( $unit_id );
				if ( null === $row || $org_id !== $row->org_id || ! $row->is_active() ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$parent = self::row_locked( $row->parent_id );
				$org    = self::org( $org_id );
				if ( ! $org->settings->type_mode() ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type_mode' ) );
				}
				$type    = $org->settings->type( $type_id );
				$allowed = null === $parent ? array() : array_map( static fn( UnitType $t ): int => $t->id, UnitLabels::child_types( $org, $parent ) );
				if ( null === $type || ! in_array( $type_id, $allowed, true ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'type' ) );
				}
				if ( $row->type_id === $type_id ) {
					return $row;
				}
				self::assert_retype( $org_id, $row, $type );
				Db::query( 'UPDATE %i SET type_id = %d, updated_at = %s WHERE id = %d', Db::table( 'org_units' ), $type_id, Transaction::now(), $unit_id );
				( new EventWriter() )->record( new Event( Verb::UNIT_UPDATED, $actor, 0, 0, 0, $org_id, 0, 5.0, $unit_id ) );
				self::after_write( $org_id, $unit_id, 'typed', $actor );
				return new OrgUnit( $row->id, $org_id, $row->parent_id, $row->depth, $row->position, $row->name, $row->address, $row->seat_limit, $row->state, $type_id );
			}
		);
	}

	private static function assert_retype( int $org_id, OrgUnit $row, UnitType $type ): void {
		$unit_id = $row->id;
		foreach ( Db::rows( 'SELECT type_id, COUNT(*) AS n FROM %i WHERE parent_id = %d AND state = %d GROUP BY type_id ORDER BY type_id FOR UPDATE', Db::table( 'org_units' ), $unit_id, OrgUnit::ACTIVE ) as $child ) {
			if ( ! $type->may_contain( (int) $child['type_id'] ) ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'  => 'type_children',
						'type_id' => (int) $child['type_id'],
						'count'   => (int) $child['n'],
					)
				);
			}
		}
		$held = array();
		if ( ! $type->allows( Level::ALLOWS_MEMBERS ) ) {
			$held['members'] = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND location_id = %d AND left_at IS NULL LOCK IN SHARE MODE', Db::table( 'org_members' ), $org_id, $unit_id ) + count( Services::placement_repo()->rows_at_unit_locked( $unit_id ) );
		}
		if ( ! $type->allows( Level::ALLOWS_WALLET ) ) {
			$held['wallet'] = null === $row->seat_limit ? 0 : 1;
		}
		if ( ! $type->allows( Level::ALLOWS_MANAGERS ) ) {
			$held['managers'] = (int) ( Levels::not_ended( Db::rows( 'SELECT unit_id AS u, starts_on, ends_on, COUNT(*) AS n FROM %i WHERE org_id = %d AND unit_id = %d AND open_slot = 1 GROUP BY unit_id, starts_on, ends_on LOCK IN SHARE MODE', Db::table( 'role_assignments' ), $org_id, $unit_id ), 'u', InForce::day( $org_id ) )[ $unit_id ] ?? 0 );
		}
		foreach ( $held as $flag => $count ) {
			if ( $count > 0 ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason' => 'type_flags',
						'type'   => $type->id,
						'flag'   => $flag,
						'count'  => $count,
					)
				);
			}
		}
	}

	private static function org( int $org_id ): Org {
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $org;
	}

	private function existing( int $unit_id ): OrgUnit {
		Services::org_unit_repo()->forget();
		$unit = Services::org_unit_repo()->get( $unit_id );
		if ( null === $unit ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $unit;
	}

	private static function after_write( int $org_id, int $unit_id, string $what, Actor $actor ): void {
		Services::org_unit_repo()->forget( $org_id );
		Services::location_repo()->forget();
		OrgUnitRepository::bump( $org_id );
		Transaction::after_commit(
			static function () use ( $org_id, $unit_id, $what, $actor ): void {
				do_action( 'rooster_lms_unit_changed', $org_id, $unit_id, $what, $actor->user_id );
			}
		);
	}

	private static function name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
	}

	private static function address( string $address ): string {
		return mb_substr( trim( sanitize_text_field( $address ) ), 0, 255 );
	}
}
