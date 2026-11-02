<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class PlacementService {

	public const MAX = 20;

	public function add( int $org_id, int $user_id, int $unit_id, Actor $actor ): array {
		self::assert_ids( $org_id, $user_id, array( $unit_id ) );
		return $this->write(
			$org_id,
			$user_id,
			$actor,
			array( $unit_id ),
			function ( PlacementState $s ) use ( $unit_id, $actor ): void {
				if ( $s->holds( $unit_id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'duplicate' ) );
				}
				if ( count( $s->units() ) >= self::MAX ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'max_units' ) );
				}
				if ( array() === $s->units() && self::unit_scoped( $actor, $s->org_id ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				Authorize::placement_write( $actor, $s->org_id, $s->user_id, $unit_id, true );
				self::check_pools( $s, $actor, array( $unit_id ) );
				if ( 0 === $s->primary ) {
					self::set_primary( $s, $unit_id );
					return;
				}
				self::insert_extra( $s, $unit_id, $actor );
			}
		);
	}

	public function remove( int $org_id, int $user_id, int $unit_id, Actor $actor ): array {
		self::assert_ids( $org_id, $user_id, array( $unit_id ) );
		return $this->write(
			$org_id,
			$user_id,
			$actor,
			array(),
			function ( PlacementState $s ) use ( $unit_id, $actor ): void {
				if ( ! $s->holds( $unit_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Authorize::placement_write( $actor, $s->org_id, $s->user_id, $unit_id, false );
				if ( $s->primary !== $unit_id ) {
					self::end_extra( $s, $unit_id, $actor );
					return;
				}
				$oldest = $s->extras[0] ?? null;
				if ( null !== $oldest ) {
					self::end_extra( $s, $oldest->unit_id, $actor );
				}
				self::set_primary( $s, null === $oldest ? 0 : $oldest->unit_id );
			}
		);
	}

	public function move( int $org_id, int $user_id, int $from, int $to, Actor $actor ): array {
		self::assert_ids( $org_id, $user_id, array( $from, $to ) );
		return $this->write(
			$org_id,
			$user_id,
			$actor,
			$from === $to ? array() : array( $to ),
			function ( PlacementState $s ) use ( $from, $to, $actor ): void {
				if ( ! $s->holds( $from ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $from === $to ) {
					return;
				}
				if ( $s->holds( $to ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'duplicate' ) );
				}
				Authorize::placement_write( $actor, $s->org_id, $s->user_id, $from, false );
				Authorize::placement_write( $actor, $s->org_id, $s->user_id, $to, false );
				self::check_pools( $s, $actor, array( $to ) );
				if ( $s->primary === $from ) {
					self::set_primary( $s, $to );
					return;
				}
				self::end_extra( $s, $from, $actor );
				self::insert_extra( $s, $to, $actor );
			}
		);
	}

	public function make_primary( int $org_id, int $user_id, int $unit_id, Actor $actor ): array {
		self::assert_ids( $org_id, $user_id, array( $unit_id ) );
		return $this->write(
			$org_id,
			$user_id,
			$actor,
			array(),
			function ( PlacementState $s ) use ( $unit_id, $actor ): void {
				if ( ! $s->holds( $unit_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $s->primary === $unit_id ) {
					return;
				}
				Authorize::placement_write( $actor, $s->org_id, $s->user_id, $unit_id, false );
				if ( $s->primary > 0 ) {
					Authorize::placement_write( $actor, $s->org_id, $s->user_id, $s->primary, false );
				}
				$old = $s->primary;
				self::end_extra( $s, $unit_id, $actor );
				self::set_primary( $s, $unit_id );
				if ( $old > 0 ) {
					self::insert_extra( $s, $old, $actor );
				}
			}
		);
	}

	public function set( int $org_id, int $user_id, array $unit_ids, Actor $actor ): array {
		$units = CourseRepository::ids( $unit_ids );
		self::assert_ids( $org_id, $user_id, $units );
		if ( count( $units ) > self::MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'max_units' ) );
		}
		if ( self::unit_scoped( $actor, $org_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		return $this->write(
			$org_id,
			$user_id,
			$actor,
			$units,
			function ( PlacementState $s ) use ( $units, $actor ): void {
				$held = $s->units();
				$new  = array_values( array_diff( $units, $held ) );
				foreach ( array_merge( $new, array_values( array_diff( $held, $units ) ) ) as $changed ) {
					Authorize::placement_write( $actor, $s->org_id, $s->user_id, $changed, in_array( $changed, $new, true ) );
				}
				self::check_pools( $s, $actor, $new );
				$primary = $units[0] ?? 0;
				foreach ( $s->extras as $extra ) {
					if ( ! in_array( $extra->unit_id, $units, true ) || $extra->unit_id === $primary ) {
						self::end_extra( $s, $extra->unit_id, $actor );
					}
				}
				$old = $s->primary;
				if ( $old !== $primary ) {
					self::set_primary( $s, $primary );
					if ( $old > 0 && in_array( $old, $units, true ) ) {
						self::insert_extra( $s, $old, $actor );
					}
				}
				foreach ( $new as $unit ) {
					if ( $unit !== $primary ) {
						self::insert_extra( $s, $unit, $actor );
					}
				}
			}
		);
	}

	public function end_all_locked( int $org_id, int $user_id, Actor $actor ): int {
		$repo = Services::placement_repo();
		$repo->forget( $user_id );
		$rows = $repo->rows_of_locked( $org_id, $user_id );
		if ( array() === $rows ) {
			return 0;
		}
		$repo->end_rows( array_map( static fn( Placement $p ): int => $p->id, $rows ), $actor );
		$ended  = array();
		$writer = new EventWriter();
		foreach ( $rows as $row ) {
			$ended[] = $row->unit_id;
			$writer->record( new Event( Verb::MEMBER_PLACED, $actor, $user_id, 0, 0, $org_id, 0, 0.0, $row->unit_id ) );
		}
		Transaction::after_commit(
			static function () use ( $org_id, $user_id, $ended, $actor ): void {
				Services::placement_repo()->forget( $user_id );
				Services::member_repo()->forget( $user_id );
				do_action( 'rooster_lms_member_placements_changed', $org_id, $user_id, array(), $ended, $actor->user_id );
			}
		);
		return count( $rows );
	}

	private function write( int $org_id, int $user_id, Actor $actor, array $new_units, callable $work ): array {
		if ( ! $actor->is_trusted() && ( $actor->is_learner() || $actor->user_id <= 0 ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$state = Transaction::run(
			function () use ( $org_id, $user_id, $actor, $new_units, $work ): PlacementState {
			Services::people()->lock( $user_id );
				$locked = self::lock_org_and_chains( $org_id, $new_units, true );
				$row    = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				if ( null === $row || null !== $row['left_at'] ) {
					DomainError::raise( ErrorCode::NOT_A_MEMBER );
				}
				$repo = Services::placement_repo();
				$repo->forget( $user_id );
				$extras  = $repo->rows_of_person_locked( $org_id, $user_id );
				$learner = ( (int) $row['roles'] & MemberRole::LEARNER->value ) !== 0;
				$org     = $locked['org'];
				if ( ! $org->is_active() ) {
					DomainError::raise( ErrorCode::ORG_NOT_ACTIVE );
				}
				if ( ! $org->settings->multi_unit ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'multi_unit' ) );
				}
				foreach ( $new_units as $unit_id ) {
					$unit = $locked['units'][ $unit_id ] ?? null;
					if ( null === $unit || (int) $unit['org_id'] !== $org_id || OrgUnit::ACTIVE !== (int) $unit['state'] || 0 === (int) $unit['depth'] || ! UnitLabels::allows_unit( $org, OrgUnit::from_row( $unit ), Level::ALLOWS_MEMBERS ) ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason'  => 'unit',
								'unit_id' => $unit_id,
							)
						);
					}
				}
				$state = new PlacementState( $org_id, $user_id, (int) ( $row['location_id'] ?? 0 ), $extras, $learner, $locked['pools'] );
				$work( $state );
				$this->finish( $state, $actor );
				return $state;
			}
		);
		return $state->units();
	}

	private function finish( PlacementState $s, Actor $actor ): void {
		$after   = $s->units();
		$added   = array_values( array_diff( $after, $s->before ) );
		$ended   = array_values( array_diff( $s->before, $after ) );
		$primary = $s->primary !== $s->before_primary;
		if ( ! $primary && array() === $added && array() === $ended ) {
			return;
		}
		$events = array();
		foreach ( $ended as $unit ) {
			$events[] = new Event( Verb::MEMBER_PLACED, $actor, $s->user_id, 0, 0, $s->org_id, 0, 0.0, $unit );
		}
		foreach ( $added as $unit ) {
			if ( $unit !== $s->primary ) {
				$events[] = new Event( Verb::MEMBER_PLACED, $actor, $s->user_id, 0, 0, $s->org_id, 0, 1.0, $unit );
			}
		}
		if ( $primary ) {
			$events[] = new Event( Verb::MEMBER_UPDATED, $actor, $s->user_id, 0, 0, $s->org_id, 0, (float) MemberPatch::LOCATION );
			if ( $s->primary > 0 ) {
				$events[] = new Event( Verb::MEMBER_PLACED, $actor, $s->user_id, 0, 0, $s->org_id, 0, 2.0, $s->primary );
			}
		}
		( new EventWriter() )->record( ...$events );
		Services::placement_repo()->forget( $s->user_id );
		Services::member_repo()->forget( $s->user_id );
		if ( $primary ) {
			Services::programme_gate()->forget( $s->user_id );
			OrgScope::forget( $s->user_id );
		}
		$org_id   = $s->org_id;
		$user_id  = $s->user_id;
		$location = $primary ? $s->primary : null;
		Transaction::after_commit(
			static function () use ( $org_id, $user_id, $location, $added, $ended, $actor ): void {
				Services::placement_repo()->forget( $user_id );
				Services::member_repo()->forget( $user_id );
				if ( null !== $location ) {
					OrgScope::forget( $user_id );
					do_action( 'rooster_lms_member_updated', $org_id, $user_id, array( 'location_id' => $location ), $actor->user_id );
				}
				if ( array() !== $added || array() !== $ended ) {
					do_action( 'rooster_lms_member_placements_changed', $org_id, $user_id, $added, $ended, $actor->user_id );
				}
			}
		);
	}

	private static function lock_org_and_chains( int $org_id, array $units, bool $exclusive ): array {
		global $wpdb;
		$units = CourseRepository::ids( $units );
		sort( $units );
		$mode = $exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE';
		if ( array() === $units ) {
			$rows = Db::rows( SqlPart::of( 'SELECT o.* FROM %i o WHERE o.id = %d', Db::table( 'orgs' ), $org_id )->add( $mode ) );
		} else {
			$rows = Db::rows(
				SqlPart::of(
					'SELECT o.*, c.descendant_id AS rl_unit, u.id AS rlu_id, u.org_id AS rlu_org_id, u.parent_id AS rlu_parent_id, u.depth AS rlu_depth, u.position AS rlu_position, u.name AS rlu_name, u.address AS rlu_address, u.seat_limit AS rlu_seat_limit, u.state AS rlu_state, u.type_id AS rlu_type_id FROM %i o LEFT JOIN %i c ON c.descendant_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') LEFT JOIN %i u ON u.id = c.ancestor_id WHERE o.id = %d ORDER BY c.descendant_id, c.depth',
					array_merge( array( Db::table( 'orgs' ), Db::table( 'org_unit_paths' ) ), $units, array( Db::table( 'org_units' ), $org_id ) )
				)->add( $mode )
			);
		}
		if ( array() === $rows || OrgStatus::DELETED->value === (int) $rows[0]['status'] ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$org   = Org::from_row( $rows[0] );
		$own   = array();
		$pools = array();
		foreach ( array() === $units ? array() : $rows as $row ) {
			if ( ! isset( $row['rl_unit'], $row['rlu_id'] ) ) {
				continue;
			}
			$for = (int) $row['rl_unit'];
			if ( (int) $row['rlu_id'] === $for ) {
				$own[ $for ] = array(
					'id'         => $row['rlu_id'],
					'org_id'     => $row['rlu_org_id'],
					'parent_id'  => $row['rlu_parent_id'],
					'depth'      => $row['rlu_depth'],
					'position'   => $row['rlu_position'],
					'name'       => $row['rlu_name'],
					'address'    => $row['rlu_address'],
					'seat_limit' => $row['rlu_seat_limit'],
					'state'      => $row['rlu_state'],
					'type_id'    => $row['rlu_type_id'],
				);
			}
			if ( null !== $row['rlu_seat_limit'] && OrgUnit::ACTIVE === (int) $row['rlu_state'] && (int) $row['rlu_org_id'] === $org_id ) {
				$pools[ $for ][ (int) $row['rlu_id'] ] = (int) $row['rlu_seat_limit'];
			}
		}
		return array(
			'org'   => $org,
			'units' => $own,
			'pools' => $pools,
		);
	}

	private static function check_pools( PlacementState $s, Actor $actor, array $units ): void {
		if ( ! $s->learner || $actor->is_import() ) {
			return;
		}
		$pools = array();
		foreach ( $units as $unit ) {
			foreach ( $s->pools[ $unit ] ?? array() as $pool => $seats ) {
				$pools[ $pool ] = $seats;
			}
		}
		if ( array() === $pools ) {
			return;
		}
		$inside = MemberService::pool_members( $s->org_id, array_keys( $pools ), 0 );
		foreach ( $pools as $pool => $seats ) {
			$users = $inside[ $pool ] ?? array();
			if ( ! isset( $users[ $s->user_id ] ) && count( $users ) >= $seats ) {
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

	private static function set_primary( PlacementState $s, int $unit ): void {
		UnitStats::track(
			$s->org_id,
			array( $s->user_id ),
			static fn() => $unit > 0
				? Db::query( 'UPDATE %i SET location_id = %d WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $unit, $s->org_id, $s->user_id )
				: Db::query( 'UPDATE %i SET location_id = NULL WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $s->org_id, $s->user_id )
		);
		$s->primary = $unit;
	}

	private static function insert_extra( PlacementState $s, int $unit, Actor $actor ): void {
		$id          = Services::placement_repo()->insert( $s->org_id, $s->user_id, $unit, $actor );
		$s->extras[] = new Placement( $id, $s->org_id, $s->user_id, $unit, true, Transaction::now(), null, max( 0, $actor->user_id ) );
	}

	private static function end_extra( PlacementState $s, int $unit, Actor $actor ): void {
		foreach ( $s->extras as $i => $extra ) {
			if ( $extra->unit_id === $unit ) {
				Services::placement_repo()->end_rows( array( $extra->id ), $actor );
				unset( $s->extras[ $i ] );
				$s->extras = array_values( $s->extras );
				return;
			}
		}
	}

	private static function unit_scoped( Actor $actor, int $org_id ): bool {
		return ! $actor->is_trusted() && $actor->user_id > 0 && ! OrgScope::for_user( $actor->user_id )->can_manage( $org_id );
	}

	private static function assert_ids( int $org_id, int $user_id, array $units ): void {
		if ( $org_id <= 0 || $user_id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		foreach ( $units as $unit ) {
			if ( (int) $unit <= 0 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit' ) );
			}
		}
	}
}
