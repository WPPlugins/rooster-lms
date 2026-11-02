<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Lock;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\UnitStats;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class MemberService {

	public const MULTI_OPTION = 'rooster_lms_multi_members';

	public static function multi_members_seen(): bool {
		$all = wp_load_alloptions();
		return ! empty( $all[ self::MULTI_OPTION ] );
	}

	public const UNIQUE_OPTION = 'rooster_lms_regf_unique';

	private static array $parking = array();

	public static function unique_fields_seen(): bool {
		$all = wp_load_alloptions();
		return ! empty( $all[ self::UNIQUE_OPTION ] );
	}

	public static function note_unique_fields(): void {
		if ( self::unique_fields_seen() ) {
			return;
		}
		$mark = static function (): void {
			if ( ! self::unique_fields_seen() ) {
				update_option( self::UNIQUE_OPTION, 1, true );
			}
		};
		if ( Transaction::in_transaction() ) {
			Transaction::after_commit( $mark );
		} else {
			$mark();
		}
	}

	public static function parks( int $org_id, int $user_id ): bool {
		return self::$parking[ $org_id . ':' . $user_id ] ?? false;
	}

	public static function needs_unique_lock( int $org_id ): bool {
		return self::unique_fields_seen() && true === Services::org_repo()->get( $org_id )?->settings->registration_set()->has_unique();
	}

	public static function unique_lock( int $org_id ): bool {
		if ( ! Lock::can_take( Lock::regf( $org_id ) ) ) {
			return true;
		}
		Lock::exclusive( Lock::regf( $org_id ) );
		return false;
	}

	public static function rejoin( int $org_id, int $user_id, bool $park, callable $work ): mixed {
		self::$parking[ $org_id . ':' . $user_id ] = $park;
		try {
			return $work();
		} finally {
			unset( self::$parking[ $org_id . ':' . $user_id ] );
		}
	}

	public function add( int $org_id, int $user_id, int $roles, Actor $actor ): MemberResult {
		Authorize::site_admin( $actor );
		if ( $roles < 1 || $roles > 15 ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		if ( $org_id <= 0 || null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$unique = ! Lock::held( Lock::regf( $org_id ) ) && self::needs_unique_lock( $org_id );
		return Transaction::run(
			function () use ( $org_id, $user_id, $roles, $actor, $unique ): MemberResult {
				$park = $unique && self::unique_lock( $org_id );
				$now = Transaction::now();
				Services::people()->sync( $user_id );
				Services::people()->lock( $user_id );
				$current = Db::rows( 'SELECT org_id FROM %i WHERE user_id = %d AND left_at IS NULL ORDER BY org_id FOR UPDATE', Db::table( 'org_members' ), $user_id );
				$row     = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				$seat = self::gains_learner( $row, $roles ) && ! $actor->is_import();
				$others = array();
				foreach ( $current as $other ) {
					if ( (int) $other['org_id'] !== $org_id ) {
						$others[] = (int) $other['org_id'];
					}
				}
				if ( $seat ) {
					$org = Db::row( 'SELECT status, settings FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
				} elseif ( array() === $others ) {
					$org = Db::row( 'SELECT status FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
				} else {
					$org = Db::row( 'SELECT status, settings FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
				}
				if ( null === $org || OrgStatus::DELETED->value === (int) $org['status'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( OrgStatus::ACTIVE->value !== (int) $org['status'] ) {
					DomainError::raise( ErrorCode::ORG_NOT_ACTIVE );
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				if ( array() !== $others ) {
					if ( ! OrgSettings::from_json( isset( $org['settings'] ) ? (string) $org['settings'] : null )->multi_org ) {
						DomainError::raise( ErrorCode::MEMBER_ELSEWHERE );
					}
					sort( $others );
					$allowed = array_fill_keys( $others, false );
					foreach ( Db::rows( 'SELECT id, settings FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $others ), '%d' ) ) . ') ORDER BY id LOCK IN SHARE MODE', array_merge( array( Db::table( 'orgs' ) ), $others ) ) as $other ) {
						$allowed[ (int) $other['id'] ] = OrgSettings::from_json( null === $other['settings'] ? null : (string) $other['settings'] )->multi_org;
					}
					if ( ! self::several_allowed( true, array_values( $allowed ) ) ) {
						DomainError::raise( ErrorCode::MEMBER_ELSEWHERE );
					}
				}
				if ( $seat ) {
					$extra_units = null;
					if ( OrgSettings::from_json( isset( $org['settings'] ) ? (string) $org['settings'] : null )->multi_unit ) {
						$extra_units = null !== $row && null === $row['left_at']
							? array_map( static fn( Placement $p ): int => $p->unit_id, self::extras_locked( $org_id, $user_id ) )
							: array();
					}
					self::check_seat( $org_id, $user_id, $actor, null === $row ? 0 : (int) ( $row['location_id'] ?? 0 ), true, $extra_units );
				}
				if ( null === $row ) {
					UnitStats::track( $org_id, array( $user_id ), static fn() => Db::query( 'INSERT INTO %i (org_id, user_id, roles, status, joined_at, added_by, name_key) VALUES (%d, %d, %d, %d, %s, %d, COALESCE((SELECT pe.name_key FROM %i pe WHERE pe.user_id = %d), %s))', Db::table( 'org_members' ), $org_id, $user_id, $roles, MemberStatus::ACTIVE->value, $now, $actor->user_id, Db::table( 'people' ), $user_id, '' ), UnitStats::JOIN, true );
					$outcome = MemberOutcome::ADDED;
				} elseif ( null !== $row['left_at'] ) {
					self::rejoin( $org_id, $user_id, $park, static fn() => UnitStats::track( $org_id, array( $user_id ), static fn() => Db::query( 'UPDATE %i SET roles = %d, status = %d, joined_at = %s, left_at = NULL, added_by = %d, name_key = COALESCE((SELECT pe.name_key FROM %i pe WHERE pe.user_id = %d), %s) WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $roles, MemberStatus::ACTIVE->value, $now, $actor->user_id, Db::table( 'people' ), $user_id, '', $org_id, $user_id ), UnitStats::JOIN ) );
					$outcome = MemberOutcome::REJOINED;
				} elseif ( (int) $row['roles'] === $roles ) {
					return new MemberResult( MemberOutcome::UNCHANGED, Membership::from_row( $row ) );
				} else {
					Db::query( 'UPDATE %i SET roles = %d WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $roles, $org_id, $user_id );
					$outcome = MemberOutcome::ROLES_CHANGED;
				}
				$verb = MemberOutcome::ROLES_CHANGED === $outcome ? Verb::MEMBER_ROLES_CHANGED : Verb::MEMBER_ADDED;
				( new EventWriter() )->record( new Event( $verb, $actor, $user_id, 0, 0, $org_id, 0, (float) $roles ) );
				$fresh = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				$this->after_write( $org_id, $user_id, $outcome, $actor );
				if ( array() !== $others && MemberOutcome::ROLES_CHANGED !== $outcome && ! self::multi_members_seen() ) {
					Transaction::after_commit(
						static function (): void {
							if ( ! self::multi_members_seen() ) {
								update_option( self::MULTI_OPTION, 1, true );
							}
						}
					);
				}
				return new MemberResult( $outcome, null === $fresh ? null : Membership::from_row( $fresh ) );
			}
		);
	}

	public function set_roles( int $org_id, int $user_id, int $roles, Actor $actor ): MemberResult {
		if ( $roles < 1 || $roles > 15 ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		return Transaction::run(
			function () use ( $org_id, $user_id, $roles, $actor ): MemberResult {
			Services::people()->lock( $user_id );
				Authorize::members( $actor, $org_id );
				$restricted = self::restricted( $actor );
				if ( $restricted && $actor->user_id === $user_id ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				$row = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				if ( null === $row || null !== $row['left_at'] ) {
					DomainError::raise( ErrorCode::NOT_A_MEMBER );
				}
				$old = (int) $row['roles'];
				$extras = self::unit_scoped( $actor, $org_id ) && self::multi_unit( $actor, $org_id ) ? self::extras_locked( $org_id, $user_id ) : null;
				self::authorize_member( $actor, $org_id, $user_id, $row, $extras );
				if ( $restricted && ( ( $old & MemberRole::MANAGER->value ) !== 0 || ( ( $old ^ $roles ) & MemberRole::MANAGER->value ) !== 0 ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				if ( self::unit_scoped( $actor, $org_id ) && ( ( $old ^ $roles ) & ~MemberRole::LEARNER->value ) !== 0 ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				if ( $old === $roles ) {
					return new MemberResult( MemberOutcome::UNCHANGED, Membership::from_row( $row ) );
				}
				if ( self::gains_learner( $row, $roles ) ) {
					$extras = null === $extras && ! $actor->is_import() && self::multi_unit( $actor, $org_id ) ? self::extras_locked( $org_id, $user_id ) : $extras;
					self::check_seat( $org_id, $user_id, $actor, (int) ( $row['location_id'] ?? 0 ), true, null === $extras ? null : array_map( static fn( Placement $p ): int => $p->unit_id, $extras ) );
				}
				Db::query( 'UPDATE %i SET roles = %d WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $roles, $org_id, $user_id );
				( new EventWriter() )->record( new Event( Verb::MEMBER_ROLES_CHANGED, $actor, $user_id, 0, 0, $org_id, 0, (float) $roles ) );
				$row['roles'] = $roles;
				$this->after_write( $org_id, $user_id, MemberOutcome::ROLES_CHANGED, $actor );
				return new MemberResult( MemberOutcome::ROLES_CHANGED, Membership::from_row( $row ) );
			}
		);
	}

	public function remove( int $org_id, int $user_id, Actor $actor, ?bool $elsewhere = null ): MemberResult {
		return Transaction::run(
			function () use ( $org_id, $user_id, $actor, $elsewhere ): MemberResult {
			Services::people()->lock( $user_id );
				Authorize::members( $actor, $org_id );
				$restricted = self::restricted( $actor );
				if ( $restricted && $actor->user_id === $user_id ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				$row = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				if ( null === $row || null !== $row['left_at'] ) {
					return new MemberResult( MemberOutcome::UNCHANGED, null === $row ? null : Membership::from_row( $row ) );
				}
				$extras = self::unit_scoped( $actor, $org_id ) && self::multi_unit( $actor, $org_id ) ? self::extras_locked( $org_id, $user_id ) : null;
				self::authorize_member( $actor, $org_id, $user_id, $row, $extras );
				if ( $restricted && ( (int) $row['roles'] & MemberRole::MANAGER->value ) !== 0 ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				if ( $elsewhere ?? self::multi_org( $actor, $org_id ) ) {
					Services::steering()->handover_locked( $user_id, $org_id, $actor, null );
				}
				$now = Transaction::now();
				UnitStats::track( $org_id, array( $user_id ), static fn() => Db::query( 'UPDATE %i SET left_at = %s WHERE org_id = %d AND user_id = %d', Db::table( 'org_members' ), $now, $org_id, $user_id ), UnitStats::LEAVE );
				Services::placements()->end_all_locked( $org_id, $user_id, $actor );
				( new EventWriter() )->record( new Event( Verb::MEMBER_REMOVED, $actor, $user_id, 0, 0, $org_id, 0, (float) (int) $row['roles'] ) );
				$revoked = Services::grants()->revoke_all_in_org( $org_id, $user_id, self::unit_scoped( $actor, $org_id ) ? Actor::staff( $actor->user_id ) : $actor );
				Services::role_assignments()->revoke_all_for_user( $org_id, $user_id, $actor );
				OfferingService::withdraw_all_in_org( $org_id, $user_id, $actor );
				CohortService::leave_all_in_org( $org_id, $user_id, $actor );
				$row['left_at'] = $now;
				$this->after_write( $org_id, $user_id, MemberOutcome::REMOVED, $actor );
				return new MemberResult( MemberOutcome::REMOVED, Membership::from_row( $row ), $revoked );
			}
		);
	}

	public function offboard( int $user_id, Actor $actor ): int {
		Authorize::site_admin( $actor );
		if ( $user_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$member = Db::value( 'SELECT org_id FROM %i WHERE user_id = %d AND left_at IS NULL LIMIT 1 /* outside-tx */', Db::table( 'org_members' ), $user_id );
		if ( null === $member && ! Services::grant_repo()->has_active_for_user( $user_id ) ) {
			return 0;
		}
		return (int) Transaction::run(
			function () use ( $user_id, $actor ): int {
				Services::people()->lock( $user_id );
				$orgs    = Db::col( 'SELECT org_id FROM %i WHERE user_id = %d AND left_at IS NULL ORDER BY org_id FOR UPDATE', Db::table( 'org_members' ), $user_id );
				$revoked = 0;
				$left    = count( $orgs );
				foreach ( $orgs as $org_id ) {
					$revoked += $this->remove( (int) $org_id, $user_id, $actor, $left > 1 )->revoked_grants;
					--$left;
				}
				return $revoked + Services::grants()->revoke_all_for_user( $user_id, $actor );
			}
		);
	}

	private static function assert_takes_members_locked( int $org_id, int $unit_id ): void {
		$org  = Db::row( 'SELECT * FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
		$unit = null === $org ? null : Db::row( 'SELECT * FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'org_units' ), $unit_id );
		if ( null === $org || null === $unit ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'location' ) );
		}
		$org  = Org::from_row( $org );
		$unit = OrgUnit::from_row( $unit );
		if ( $unit->is_root() || $unit->org_id !== $org_id || ! $unit->is_active() || ! UnitLabels::allows_unit( $org, $unit, Level::ALLOWS_MEMBERS ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'location' ) );
		}
	}

	public function update_profile( int $org_id, int $user_id, MemberPatch $patch, Actor $actor ): MemberResult {
		Authorize::members( $actor, $org_id );
		if ( null !== $patch->job_role_id && $patch->job_role_id > 0 ) {
			$roles = array_map( static fn( JobRole $r ): int => $r->id, Services::job_role_repo()->for_org( $org_id ) );
			if ( ! in_array( $patch->job_role_id, $roles, true ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'job_role' ) );
			}
		}
		$typed = false;
		if ( null !== $patch->location_id && $patch->location_id > 0 ) {
			$unit = Services::org_unit_repo()->get( $patch->location_id );
			$org  = null === $unit ? null : Services::org_repo()->get( $org_id );
			if ( null === $unit || $unit->is_root() || $unit->org_id !== $org_id || ! $unit->is_active() || null === $org || ! UnitLabels::allows_unit( $org, $unit, Level::ALLOWS_MEMBERS ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'location' ) );
			}
			$typed = $org->settings->type_mode();
		}
		if ( null !== $patch->active_until && '' !== $patch->active_until && ! StaffStatus::is_ymd( $patch->active_until ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'active_until' ) );
		}
		if ( $patch->is_empty() ) {
			$current = Services::member_repo()->get( $org_id, $user_id );
			if ( null === $current || ! $current->is_current() ) {
				DomainError::raise( ErrorCode::NOT_A_MEMBER );
			}
			return new MemberResult( MemberOutcome::UNCHANGED, $current );
		}
		$result = Transaction::run(
			function () use ( $org_id, $user_id, $patch, $actor, $typed ): array {
			Services::people()->lock( $user_id );
				if ( $typed && null !== $patch->location_id && $patch->location_id > 0 ) {
					self::assert_takes_members_locked( $org_id, (int) $patch->location_id );
				}
				$row = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				if ( null === $row || null !== $row['left_at'] ) {
					DomainError::raise( ErrorCode::NOT_A_MEMBER );
				}
				$multi  = self::multi_unit( $actor, $org_id );
				$extras = $multi ? self::extras_locked( $org_id, $user_id ) : null;
				$wide   = null !== $patch->job_role_id || null !== $patch->status || null !== $patch->active_until;
				self::authorize_member( $actor, $org_id, $user_id, $row, $wide ? $extras : null );
				$current_unit = (int) ( $row['location_id'] ?? 0 );
				$promoted = null;
				if ( null !== $extras && null !== $patch->location_id && $patch->location_id <= 0 && $current_unit > 0 && array() !== $extras ) {
					$promoted = $extras[0];
					$patch    = new MemberPatch( $patch->job_role_id, $promoted->unit_id, $patch->status, $patch->active_until );
				}
				if ( null !== $patch->location_id && $current_unit !== $patch->location_id ) {
					Authorize::member_write( $actor, $org_id, $patch->location_id );
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				$old     = Membership::from_row( $row );
				$set     = array();
				$args    = array();
				$bits    = 0;
				$changed = array();
				if ( null !== $patch->job_role_id && $patch->job_role_id > 0 && $patch->job_role_id !== $old->job_role_id && ! JobRoleService::hold( array( $patch->job_role_id ) ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'job_role' ) );
				}
				if ( null !== $patch->job_role_id && $patch->job_role_id !== $old->job_role_id ) {
					$set[]                  = $patch->job_role_id > 0 ? 'job_role_id = %d' : 'job_role_id = NULL';
					$args                   = $patch->job_role_id > 0 ? array_merge( $args, array( $patch->job_role_id ) ) : $args;
					$bits                  |= MemberPatch::JOB_ROLE;
					$changed['job_role_id'] = $patch->job_role_id;
				}
				if ( null !== $patch->location_id && $patch->location_id !== $old->location_id ) {
					$set[]                  = $patch->location_id > 0 ? 'location_id = %d' : 'location_id = NULL';
					$args                   = $patch->location_id > 0 ? array_merge( $args, array( $patch->location_id ) ) : $args;
					$bits                  |= MemberPatch::LOCATION;
					$changed['location_id'] = $patch->location_id;
				}
				if ( null !== $patch->status && $patch->status !== $old->status ) {
					$set[]             = 'status = %d';
					$args[]            = $patch->status->value;
					$bits             |= MemberPatch::STATUS;
					$changed['status'] = $patch->status->slug();
				}
				$until = null === $patch->active_until ? $old->active_until : ( '' === $patch->active_until ? null : $patch->active_until );
				if ( null !== $patch->active_until && $until !== $old->active_until ) {
					$set[]                   = null === $until ? 'active_until = NULL' : 'active_until = %s';
					$args                    = null === $until ? $args : array_merge( $args, array( $until ) );
					$bits                   |= MemberPatch::ACTIVE_UNTIL;
					$changed['active_until'] = $until;
				}
				if ( 0 === $bits ) {
					return array( new MemberResult( MemberOutcome::UNCHANGED, $old ), array(), 0 );
				}
				if ( ( $bits & MemberPatch::LOCATION ) !== 0 && $old->has( MemberRole::LEARNER ) && (int) $patch->location_id > 0 && null === $promoted ) {
					self::check_seat( $org_id, $user_id, $actor, (int) $patch->location_id, false, null === $extras ? null : array() );
				}
				$absorbed = array();
				foreach ( ( $bits & MemberPatch::LOCATION ) !== 0 && null !== $extras ? $extras : array() as $extra ) {
					if ( $extra->unit_id === (int) $patch->location_id ) {
						$absorbed[] = $extra;
					}
				}
				if ( array() !== $absorbed ) {
					Services::placement_repo()->end_rows( array_map( static fn( Placement $p ): int => $p->id, $absorbed ), $actor );
					Services::placement_repo()->forget( $user_id );
				}
				$update = static fn() => Db::query( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE org_id = %d AND user_id = %d', array_merge( array( Db::table( 'org_members' ) ), $args, array( $org_id, $user_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the query is built above from constant SQL and placeholders only; every value is a replacement.
				if ( ( $bits & MemberPatch::LOCATION ) !== 0 ) {
					UnitStats::track( $org_id, array( $user_id ), $update );
				} else {
					$update();
				}
				$placed = array(
					'events' => array(),
					'added'  => array(),
					'ended'  => array(),
				);
				$events = array( new Event( Verb::MEMBER_UPDATED, $actor, $user_id, 0, 0, $org_id, 0, (float) $bits ) );
				if ( null !== $extras && ( $bits & MemberPatch::LOCATION ) !== 0 ) {
					$placed = self::placed_events( $org_id, $user_id, $actor, $current_unit, (int) $patch->location_id, $extras );
					$events = array_merge( $events, $placed['events'] );
				}
				( new EventWriter() )->record( ...$events );
				if ( ( $bits & MemberPatch::JOB_ROLE ) !== 0 && $old->has( MemberRole::LEARNER ) ) {
					Services::notifier()->queue(
						\RoosterLMS\Notify\NotificationKey::JOB_ROLE_CHANGED,
						$user_id,
						$org_id,
						array(
							'from' => $old->job_role_id,
							'to'   => (int) $patch->job_role_id,
						),
						$actor
					);
				}
				$fresh = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
				Services::member_repo()->forget( $user_id );
				Services::programme_gate()->forget( $user_id );
				$moved = ( $bits & MemberPatch::LOCATION ) !== 0;
				if ( $moved ) {
					OrgScope::forget( $user_id );
				}
				$changed_keys = $changed;
				if ( $moved && null !== $extras ) {
					Services::placement_repo()->forget( $user_id );
				}
				Transaction::after_commit(
					static function () use ( $org_id, $user_id, $changed_keys, $actor, $moved, $placed ): void {
						if ( $moved ) {
							OrgScope::forget( $user_id );
						}
						if ( array() !== $placed['added'] || array() !== $placed['ended'] ) {
							Services::placement_repo()->forget( $user_id );
							do_action( 'rooster_lms_member_placements_changed', $org_id, $user_id, $placed['added'], $placed['ended'], $actor->user_id );
						}
						do_action( 'rooster_lms_member_updated', $org_id, $user_id, $changed_keys, $actor->user_id );
					}
				);
				return array( new MemberResult( MemberOutcome::UPDATED, null === $fresh ? null : Membership::from_row( $fresh ) ), $changed, $bits );
			}
		);
		if ( ( $result[2] & MemberPatch::JOB_ROLE ) !== 0 ) {
			Services::programme()->reconcile_learner( $org_id, $user_id, $actor, false );
		}
		return $result[0];
	}

	private static function restricted( Actor $actor ): bool {
		return ! $actor->is_trusted() && ! $actor->is_site_admin();
	}

	private static function unit_scoped( Actor $actor, int $org_id ): bool {
		return ! $actor->is_trusted() && ! $actor->is_site_admin() && $actor->user_id > 0 && ! OrgScope::for_user( $actor->user_id )->can_manage( $org_id );
	}

	private static function authorize_member( Actor $actor, int $org_id, int $user_id, array $row, ?array $extras = null ): void {
		Authorize::member_write( $actor, $org_id, (int) ( $row['location_id'] ?? 0 ) );
		foreach ( $extras ?? array() as $extra ) {
			Authorize::member_write( $actor, $org_id, $extra->unit_id );
		}
		if ( self::unit_scoped( $actor, $org_id ) && ! OrgScope::for_user( $actor->user_id )->outranks( $org_id, (int) $row['roles'], OrgScope::target( $org_id, $user_id )['units'] ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private static function check_seat( int $org_id, int $user_id, Actor $actor, int $unit_id = 0, bool $org_check = true, ?array $extra_units = null ): void {
		if ( $actor->is_import() ) {
			return;
		}
		$pools = array();
		$units = null === $extra_units ? array() : array_values( array_diff( \RoosterLMS\Content\CourseRepository::ids( $extra_units ), array( $unit_id ) ) );
		if ( array() !== $units ) {
			$all   = \RoosterLMS\Content\CourseRepository::ids( array_merge( $unit_id > 0 ? array( $unit_id ) : array(), $units ) );
			$rows  = Db::rows(

					'SELECT o.seat_limit, u.id AS rl_pool, u.seat_limit AS rl_seats FROM %i o LEFT JOIN %i c ON c.descendant_id IN (' . implode( ',', array_fill( 0, count( $all ), '%d' ) ) . ') LEFT JOIN %i u ON u.id = c.ancestor_id AND u.org_id = o.id AND u.seat_limit IS NOT NULL AND u.state = %d WHERE o.id = %d ORDER BY c.descendant_id, c.depth FOR UPDATE',
					array_merge( array( Db::table( 'orgs' ), Db::table( 'org_unit_paths' ) ), $all, array( Db::table( 'org_units' ), OrgUnit::ACTIVE, $org_id ) )

			);
			$limit = $rows[0]['seat_limit'] ?? null;
			foreach ( $rows as $row ) {
				if ( isset( $row['rl_pool'] ) ) {
					$pools[ (int) $row['rl_pool'] ] = (int) $row['rl_seats'];
				}
			}
		} elseif ( $unit_id > 0 ) {
			$rows  = Db::rows(

					'SELECT o.seat_limit, u.id AS rl_pool, u.seat_limit AS rl_seats FROM %i o LEFT JOIN %i c ON c.descendant_id = %d LEFT JOIN %i u ON u.id = c.ancestor_id AND u.org_id = o.id AND u.seat_limit IS NOT NULL AND u.state = %d WHERE o.id = %d ORDER BY c.depth FOR UPDATE',
					Db::table( 'orgs' ),
					Db::table( 'org_unit_paths' ),
					$unit_id,
					Db::table( 'org_units' ),
					OrgUnit::ACTIVE,
					$org_id

			);
			$limit = $rows[0]['seat_limit'] ?? null;
			foreach ( $rows as $row ) {
				if ( isset( $row['rl_pool'] ) ) {
					$pools[ (int) $row['rl_pool'] ] = (int) $row['rl_seats'];
				}
			}
		} else {
			$limit = Db::value( 'SELECT seat_limit FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $org_id );
		}
		if ( $org_check && null !== $limit ) {
			$taken = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0 AND user_id <> %d LOCK IN SHARE MODE', Db::table( 'org_members' ), $org_id, MemberRole::LEARNER->value, $user_id );
			if ( $taken >= (int) $limit ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
			}
		}
		if ( array() === $pools ) {
			return;
		}
		if ( null !== $extra_units ) {
			$inside = self::pool_members( $org_id, array_keys( $pools ), 0 );
			foreach ( $pools as $pool_id => $seats ) {
				$users = $inside[ $pool_id ] ?? array();
				if ( ! isset( $users[ $user_id ] ) && count( $users ) >= $seats ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason'  => 'unit_seats',
							'unit_id' => $pool_id,
						)
					);
				}
			}
			return;
		}
		$taken = self::pool_learners( $org_id, array_keys( $pools ), $user_id, true );
		foreach ( $pools as $pool_id => $seats ) {
			if ( ( $taken[ $pool_id ] ?? 0 ) >= $seats ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'reason'  => 'unit_seats',
						'unit_id' => $pool_id,
					)
				);
			}
		}
	}

	public static function pool_learners( int $org_id, array $pools, int $exclude = 0, bool $locked = false, bool $extras = false ): array {
		$pools = array_values( array_unique( array_map( 'intval', $pools ) ) );
		$out   = array_fill_keys( $pools, 0 );
		if ( array() === $pools ) {
			return $out;
		}
		if ( $extras ) {
			foreach ( self::pool_members( $org_id, $pools, $exclude, $locked ) as $pool => $users ) {
				$out[ $pool ] = count( $users );
			}
			return $out;
		}
		if ( $locked ) {
			$rows = Db::rows(

					'SELECT p.ancestor_id, COUNT(*) AS rl_taken FROM %i m JOIN %i p ON p.descendant_id = m.location_id WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND m.user_id <> %d AND p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $pools ), '%d' ) ) . ') GROUP BY p.ancestor_id LOCK IN SHARE MODE',
					array_merge( array( Db::table( 'org_members' ), Db::table( 'org_unit_paths' ), $org_id, MemberRole::LEARNER->value, $exclude ), $pools )

			);
		} else {
			$rows = Db::rows(

					'SELECT p.ancestor_id, COUNT(*) AS rl_taken FROM %i m JOIN %i p ON p.descendant_id = m.location_id WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND m.user_id <> %d AND p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $pools ), '%d' ) ) . ') GROUP BY p.ancestor_id /* outside-tx */',
					array_merge( array( Db::table( 'org_members' ), Db::table( 'org_unit_paths' ), $org_id, MemberRole::LEARNER->value, $exclude ), $pools )

			);
		}
		foreach ( $rows as $row ) {
			$out[ (int) $row['ancestor_id'] ] = (int) $row['rl_taken'];
		}
		return $out;
	}

	public static function pool_members( int $org_id, array $pools, int $exclude = 0, bool $locked = true ): array {
		$pools = \RoosterLMS\Content\CourseRepository::ids( $pools );
		$out   = array_fill_keys( $pools, array() );
		if ( array() === $pools ) {
			return $out;
		}
		$args = array_merge( array( Db::table( 'org_members' ), Db::table( 'org_unit_paths' ), $org_id, MemberRole::LEARNER->value, $exclude ), $pools );
		$rows = $locked
			? Db::rows( 'SELECT p.ancestor_id, m.user_id FROM %i m JOIN %i p ON p.descendant_id = m.location_id WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND m.user_id <> %d AND p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $pools ), '%d' ) ) . ') LOCK IN SHARE MODE', $args )
			: Db::rows( 'SELECT p.ancestor_id, m.user_id FROM %i m JOIN %i p ON p.descendant_id = m.location_id WHERE m.org_id = %d AND m.left_at IS NULL AND ( m.roles & %d ) <> 0 AND m.user_id <> %d AND p.ancestor_id IN (' . implode( ',', array_fill( 0, count( $pools ), '%d' ) ) . ') /* outside-tx */', $args );
		foreach ( $rows as $row ) {
			$out[ (int) $row['ancestor_id'] ][ (int) $row['user_id'] ] = true;
		}
		foreach ( Services::placement_repo()->pool_rows_locked( $org_id, $pools, $exclude ) as $row ) {
			$out[ $row['pool'] ][ $row['user'] ] = true;
		}
		return $out;
	}

	private static function multi_unit( Actor $actor, int $org_id ): bool {
		if ( ! $actor->is_trusted() && $actor->user_id > 0 ) {
			return OrgScope::for_user( $actor->user_id )->multi_unit( $org_id );
		}
		return (bool) Services::org_repo()->get( $org_id )?->settings->multi_unit;
	}

	public static function several_allowed( bool $target, array $others ): bool {
		if ( array() === $others ) {
			return true;
		}
		return $target && ! in_array( false, $others, true );
	}

	public static function may_join( int $org_id, int $user_id ): bool {
		$others = array();
		foreach ( Services::member_repo()->memberships_of( $user_id ) as $membership ) {
			if ( $membership->org_id === $org_id ) {
				return true;
			}
			$settings = Services::member_repo()->org_settings_seen( $membership->org_id ) ?? Services::org_repo()->get( $membership->org_id )?->settings;
			$others[] = true === $settings?->multi_org;
		}
		if ( array() === $others ) {
			return true;
		}
		return self::several_allowed( true === Services::org_repo()->get( $org_id )?->settings->multi_org, $others );
	}

	private static function multi_org( Actor $actor, int $org_id ): bool {
		if ( ! $actor->is_trusted() && $actor->user_id > 0 ) {
			return OrgScope::for_user( $actor->user_id )->multi_org( $org_id );
		}
		return (bool) Services::org_repo()->get( $org_id )?->settings->multi_org;
	}

	private static function extras_locked( int $org_id, int $user_id ): array {
		return Services::placement_repo()->rows_of_person_locked( $org_id, $user_id );
	}

	private static function placed_events( int $org_id, int $user_id, Actor $actor, int $from, int $to, array $extras ): array {
		$held   = array_map( static fn( Placement $p ): int => $p->unit_id, $extras );
		$added  = $to > 0 && ! in_array( $to, $held, true ) ? array( $to ) : array();
		$ended  = $from > 0 && $from !== $to ? array( $from ) : array();
		$events = array();
		foreach ( $ended as $unit ) {
			$events[] = new Event( Verb::MEMBER_PLACED, $actor, $user_id, 0, 0, $org_id, 0, 0.0, $unit );
		}
		if ( $to > 0 ) {
			$events[] = new Event( Verb::MEMBER_PLACED, $actor, $user_id, 0, 0, $org_id, 0, 2.0, $to );
		}
		return array(
			'events' => $events,
			'added'  => $added,
			'ended'  => $ended,
		);
	}

	private static function gains_learner( ?array $row, int $roles ): bool {
		if ( ( $roles & MemberRole::LEARNER->value ) === 0 ) {
			return false;
		}
		return null === $row || null !== $row['left_at'] || ( (int) $row['roles'] & MemberRole::LEARNER->value ) === 0;
	}

	private function after_write( int $org_id, int $user_id, MemberOutcome $outcome, Actor $actor ): void {
		Services::member_repo()->forget( $user_id );
		Services::gate()->forget();
		Services::visibility()->forget( $user_id );
		Services::visibility()->bump( true );
		Transaction::after_commit(
			static function () use ( $org_id, $user_id, $outcome, $actor ): void {
				OrgScope::forget( $user_id );
				do_action( 'rooster_lms_member_changed', $org_id, $user_id, $outcome->value, $actor->user_id );
			}
		);
	}
}
