<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class RoleAssignmentService {

	public function assign( int $org_id, int $user_id, int $unit_id, int $roles, Actor $actor, ?string $starts_on = null, ?string $ends_on = null ): RoleAssignment {
		Authorize::unit_write( $actor, $org_id, $unit_id );
		if ( $roles <= 0 || ( $roles & ~RoleAssignment::ROLES ) !== 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'roles' ) );
		}
		$starts_on = null === $starts_on || '' === $starts_on ? null : $starts_on;
		$ends_on   = null === $ends_on || '' === $ends_on ? null : $ends_on;
		if ( ( null !== $starts_on && ! StaffStatus::is_ymd( $starts_on ) ) || ( null !== $ends_on && ! StaffStatus::is_ymd( $ends_on ) ) || ( null !== $starts_on && null !== $ends_on && $ends_on < $starts_on ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'dates' ) );
		}
		$unit = Services::org_unit_repo()->get( $unit_id );
		if ( null === $unit || $unit->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $unit->is_root() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'root' ) );
		}
		return Transaction::run(
			function () use ( $org_id, $user_id, $unit_id, $roles, $actor, $starts_on, $ends_on ): RoleAssignment {
			Services::people()->lock( $user_id );
				$unit = Db::row( 'SELECT id, org_id, parent_id, depth, position, name, address, seat_limit, state, type_id FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'org_units' ), $unit_id );
				if ( null === $unit || (int) $unit['org_id'] !== $org_id ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( OrgUnit::ACTIVE !== (int) $unit['state'] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit' ) );
				}
				$org = Services::org_repo()->get( $org_id );
				if ( null === $org || ! UnitLabels::allows_unit( $org, OrgUnit::from_row( $unit ), Level::ALLOWS_MANAGERS ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'level' ) );
				}
				if ( null === Db::value( 'SELECT roles FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL LOCK IN SHARE MODE', Db::table( 'org_members' ), $org_id, $user_id ) ) {
					DomainError::raise( ErrorCode::NOT_A_MEMBER );
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				$open    = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d AND unit_id = %d AND open_slot = 1 FOR UPDATE', Db::table( 'role_assignments' ), $org_id, $user_id, $unit_id );
				$current = null === $open ? null : RoleAssignment::from_row( $open );
				$same    = null !== $current && $current->roles === $roles && $current->starts_on === $starts_on && $current->ends_on === $ends_on;
				if ( ( ( $roles | ( $current?->roles ?? 0 ) ) & MemberRole::MANAGER->value ) !== 0 && ! $same ) {
					self::above( $actor, $org_id, $unit_id );
				}
				if ( null !== $current ) {
					if ( $same ) {
						return $current;
					}
					Db::query(

							'UPDATE %i SET roles = %d, starts_on = NULLIF(%s, \'\'), ends_on = NULLIF(%s, \'\') WHERE id = %d',
							Db::table( 'role_assignments' ),
							$roles,
							(string) $starts_on,
							(string) $ends_on,
							$current->id

					);
					$id = $current->id;
				} else {
					Db::query(

							'INSERT INTO %i (org_id, user_id, unit_id, roles, open_slot, starts_on, ends_on, created_by, created_at) VALUES (%d, %d, %d, %d, 1, NULLIF(%s, \'\'), NULLIF(%s, \'\'), %d, %s)',
							Db::table( 'role_assignments' ),
							$org_id,
							$user_id,
							$unit_id,
							$roles,
							(string) $starts_on,
							(string) $ends_on,
							$actor->user_id,
							Transaction::now()

					);
					$id = Db::insert_id();
				}
				( new EventWriter() )->record( new Event( Verb::ROLE_ASSIGNED, $actor, $user_id, 0, 0, $org_id, 0, (float) $roles, $unit_id ) );
				self::after_write( $org_id, $user_id, $unit_id, $roles, 'assigned', $actor );
				$fresh = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'role_assignments' ), $id );
				if ( null === $fresh ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				return RoleAssignment::from_row( $fresh );
			}
		);
	}

	public function revoke( int $id, Actor $actor ): bool {
		$assignment = Services::role_assignment_repo()->get( $id );
		if ( null === $assignment ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::unit_write( $actor, $assignment->org_id, $assignment->unit_id );
		if ( $assignment->has( MemberRole::MANAGER ) ) {
			self::above( $actor, $assignment->org_id, $assignment->unit_id );
		}
		$user_id = $assignment->user_id;
		return (bool) Transaction::run(
			function () use ( $id, $user_id, $actor ): bool {
			Services::people()->lock( $user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'role_assignments' ), $id );
				if ( null === $row || null === $row['open_slot'] ) {
					return false;
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				$this->revoke_rows_in_tx( array( $row ), $actor );
				return true;
			}
		);
	}

	public function revoke_all_for_user( int $org_id, int $user_id, Actor $actor ): int {
		$rows = array_values( array_filter( $this->open_rows_locked( 'user_id', $user_id ), static fn( array $r ): bool => (int) $r['org_id'] === $org_id ) );
		$this->revoke_rows_in_tx( $rows, $actor );
		return count( $rows );
	}

	public function open_rows_locked( string $column, int $id ): array {
		$column = 'unit_id' === $column ? 'unit_id' : 'user_id';
		return Db::rows( 'SELECT * FROM %i WHERE %i = %d AND open_slot = 1 ORDER BY id FOR UPDATE', Db::table( 'role_assignments' ), $column, $id );
	}

	public function revoke_rows_in_tx( array $rows, Actor $actor ): void {
		if ( array() === $rows ) {
			return;
		}
		$ids    = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$events = array();
		Db::query(

				'UPDATE %i SET open_slot = NULL, revoked_at = %s, revoked_by = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND open_slot = 1',
				array_merge( array( Db::table( 'role_assignments' ), Transaction::now(), $actor->user_id ), $ids )

		);
		foreach ( $rows as $row ) {
			$events[] = new Event( Verb::ROLE_REVOKED, $actor, (int) $row['user_id'], 0, 0, (int) $row['org_id'], 0, (float) (int) $row['roles'], (int) $row['unit_id'] );
			self::after_write( (int) $row['org_id'], (int) $row['user_id'], (int) $row['unit_id'], (int) $row['roles'], 'revoked', $actor );
		}
		( new EventWriter() )->record( ...$events );
	}

	private static function above( Actor $actor, int $org_id, int $unit_id ): void {
		if ( $actor->is_trusted() || $actor->is_site_admin() ) {
			return;
		}
		$scope = OrgScope::for_user( $actor->user_id );
		if ( ! $scope->can_manage( $org_id ) && ( $scope->roles_above( $org_id, $unit_id ) & MemberRole::MANAGER->value ) === 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private static function after_write( int $org_id, int $user_id, int $unit_id, int $roles, string $what, Actor $actor ): void {
		Services::role_assignment_repo()->forget( $user_id );
		Transaction::after_commit(
			static function () use ( $org_id, $user_id, $unit_id, $roles, $what, $actor ): void {
				OrgScope::forget( $user_id );
				Services::role_assignment_repo()->forget( $user_id );
				Roles::sync( $user_id );
				do_action( 'rooster_lms_role_assignment_changed', $org_id, $user_id, $unit_id, $roles, $what, $actor->user_id );
			}
		);
	}
}
