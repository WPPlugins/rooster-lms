<?php

namespace RoosterLMS\Plans;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\Enrolment\GrantSource;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\MemberRole;

defined( 'ABSPATH' ) || exit;

final class PlanAssignments {

	public function assign_org( int $plan_id, int $org_id, Actor $actor, array $options = array() ): AssignmentResult {
		PlanService::authorize( $actor );
		$plan = $this->plan( $plan_id, PlanKind::ORGANISATION );
		if ( null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$o       = $this->options( $plan, $options );
		$pending = ! empty( $options['pending'] );
		if ( ! empty( $options['dry_run'] ) ) {
			$preview = $this->preview( $plan, $org_id, $o, $actor );
			return new AssignmentResult( null, $preview['estimate'], self::preview_array( $preview ) );
		}
		if ( ! $pending ) {
			self::check_seats( $o['seats'], Services::plan_repo()->seats_in_use( $org_id ) );
			$change = $this->import_template( $plan, $org_id, $actor, (string) ( $options['confirm'] ?? '' ) );
			if ( $change->needs_confirmation ) {
				return new AssignmentResult( null, $change );
			}
		} else {
			$change = ChangeResult::none();
		}
		$id = (int) Transaction::run(
			function () use ( $plan, $org_id, $o, $pending, $actor ): int {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d AND status <> %d FOR UPDATE', Db::table( 'orgs' ), $org_id, \RoosterLMS\Orgs\OrgStatus::DELETED->value ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				foreach ( Db::rows( 'SELECT id, plan_id FROM %i WHERE org_id = %d AND open_slot = 1 ORDER BY id FOR UPDATE', Db::table( 'plan_assignments' ), $org_id ) as $open ) {
					if ( (int) $open['plan_id'] === $plan->id ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'assigned' ) );
					}
					$this->set_status_locked( (int) $open['id'], AssignmentStatus::CANCELLED, $actor );
				}
				if ( ! $pending ) {
					self::check_seats( $o['seats'], self::seats_in_use_locked( $org_id ) );
				}
				$id = $this->insert( $plan->id, $org_id, 0, $pending ? AssignmentStatus::PENDING : AssignmentStatus::ACTIVE, $o, $actor );
				if ( ! $pending ) {
					self::write_seat_limit( $org_id, $o['seats'] );
				}
				return $id;
			}
		);
		Services::org_repo()->forget( $org_id );
		return new AssignmentResult( Services::plan_repo()->assignment( $id ), $change );
	}

	public function preview_org( int $plan_id, int $org_id, Actor $actor, array $options = array() ): array {
		PlanService::authorize( $actor );
		$plan = $this->plan( $plan_id, PlanKind::ORGANISATION );
		if ( null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return self::preview_array( $this->preview( $plan, $org_id, $this->options( $plan, $options ), $actor ) );
	}

	private function preview( Plan $plan, int $org_id, array $o, Actor $actor ): array {
		$in_use = Services::plan_repo()->seats_in_use( $org_id );
		$open   = Services::plan_repo()->open_for_org( $org_id );
		$active = array();
		foreach ( Services::course_repo()->get_many( Services::plan_repo()->course_ids( $plan->id ) ) as $course ) {
			if ( $course->is_active() ) {
				$active[] = $course->id;
			}
		}
		$in_cat   = array() === $active ? array() : Services::catalogue_repo()->contains( $org_id, $active );
		$added    = array_values( array_filter( $active, static fn( int $id ): bool => ! ( $in_cat[ $id ] ?? false ) ) );
		$template = null;
		$estimate = new ChangeResult( false, false, '', 0, 0, 0 );
		if ( $plan->access_template_id > 0 ) {
			$template = Services::access_templates()->preview_import( $org_id, $plan->access_template_id, $added, self::internal( $actor ) );
			$estimate = $template['estimate'];
			unset( $template['estimate'] );
		}
		return array(
			'plan_id'         => $plan->id,
			'org_id'          => $org_id,
			'seats'           => $o['seats'],
			'seats_in_use'    => $in_use,
			'seats_ok'        => null === $o['seats'] || $o['seats'] >= $in_use,
			'assigned'        => null !== $open && $open->plan_id === $plan->id,
			'replaces'        => null !== $open && $open->plan_id !== $plan->id ? $open->id : 0,
			'catalogue_added' => $added,
			'template'        => $template,
			'estimate'        => $estimate,
		);
	}

	private static function preview_array( array $preview ): array {
		$estimate = $preview['estimate'];
		unset( $preview['estimate'] );
		$preview['learners']           = $estimate instanceof ChangeResult ? $estimate->learners : 0;
		$preview['grants_removed']     = $estimate instanceof ChangeResult ? $estimate->grants_removed : 0;
		$preview['needs_confirmation'] = $estimate instanceof ChangeResult && $estimate->needs_confirmation;
		return $preview;
	}

	public function assign_user( int $plan_id, int $user_id, Actor $actor, array $options = array() ): AssignmentResult {
		PlanService::authorize( $actor );
		$plan = $this->plan( $plan_id, PlanKind::INDIVIDUAL );
		if ( $user_id <= 0 || null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$o       = $this->options( $plan, $options );
		$pending = ! empty( $options['pending'] );
		$id      = (int) Transaction::run(
			function () use ( $plan, $user_id, $o, $pending, $actor ): int {
			Services::people()->lock( $user_id );
				if ( null !== Db::value( 'SELECT id FROM %i WHERE plan_id = %d AND org_id = 0 AND user_id = %d AND open_slot = 1 FOR UPDATE', Db::table( 'plan_assignments' ), $plan->id, $user_id ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'assigned' ) );
				}
				$id = $this->insert( $plan->id, 0, $user_id, $pending ? AssignmentStatus::PENDING : AssignmentStatus::ACTIVE, $o, $actor );
				if ( ! $pending ) {
					$this->grant_courses( $plan, $user_id, $o['ends_at'], $actor );
				}
				return $id;
			}
		);
		return new AssignmentResult( Services::plan_repo()->assignment( $id ), ChangeResult::none() );
	}

	public function activate( int $assignment_id, Actor $actor, string $confirm = '' ): AssignmentResult {
		PlanService::authorize( $actor );
		$a    = $this->assignment( $assignment_id );
		$plan = Services::plan_repo()->get( $a->plan_id );
		if ( AssignmentStatus::PENDING !== $a->status || null === $plan ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		$change = ChangeResult::none();
		if ( $a->org_id > 0 ) {
			self::check_seats( $a->seats, Services::plan_repo()->seats_in_use( $a->org_id ) );
			$change = $this->import_template( $plan, $a->org_id, $actor, $confirm );
			if ( $change->needs_confirmation ) {
				return new AssignmentResult( null, $change );
			}
		}
		Transaction::run(
			function () use ( $a, $plan, $actor ): void {
			if ( $a->org_id > 0 ) {
					Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $a->org_id );
					self::check_seats( $a->seats, self::seats_in_use_locked( $a->org_id ) );
				} else {
					Services::people()->lock( $a->user_id );
				}
				$status = (int) Db::value( 'SELECT status FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $a->id );
				if ( AssignmentStatus::PENDING->value !== $status ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
				}
				$this->set_status_locked( $a->id, AssignmentStatus::ACTIVE, $actor );
				if ( $a->org_id > 0 ) {
					self::write_seat_limit( $a->org_id, $a->seats );
				} else {
					$this->grant_courses( $plan, $a->user_id, $a->ends_at, $actor );
				}
			}
		);
		if ( $a->org_id > 0 ) {
			Services::org_repo()->forget( $a->org_id );
		}
		return new AssignmentResult( Services::plan_repo()->assignment( $a->id ), $change );
	}

	public function extend( int $assignment_id, ?string $ends_at, Actor $actor ): PlanAssignment {
		PlanService::authorize( $actor );
		$a = $this->assignment( $assignment_id );
		if ( AssignmentStatus::CANCELLED === $a->status || AssignmentStatus::PENDING === $a->status ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		if ( null !== $ends_at && ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $ends_at ) || $ends_at <= Clock::now() ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ends_at' ) );
		}
		$plan   = Services::plan_repo()->get( $a->plan_id );
		$lapsed = AssignmentStatus::LAPSED === $a->status;
		Transaction::run(
			function () use ( $a, $ends_at, $lapsed, $actor ): void {
				if ( $a->user_id > 0 ) {
					Services::people()->lock( $a->user_id );
				}
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $a->id );
				if ( $lapsed ) {
					$other = $a->org_id > 0
						? Db::value( 'SELECT id FROM %i WHERE org_id = %d AND open_slot = 1 AND id <> %d LIMIT 1 FOR UPDATE', Db::table( 'plan_assignments' ), $a->org_id, $a->id )
						: Db::value( 'SELECT id FROM %i WHERE plan_id = %d AND org_id = 0 AND user_id = %d AND open_slot = 1 AND id <> %d LIMIT 1 FOR UPDATE', Db::table( 'plan_assignments' ), $a->plan_id, $a->user_id, $a->id );
					if ( null !== $other ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'replaced' ) );
					}
				}
				if ( null === $ends_at ) {
					Db::query( 'UPDATE %i SET status = %d, open_slot = 1, ends_at = NULL, grace_ends_at = NULL, reminded = 0, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), AssignmentStatus::ACTIVE->value, Transaction::now(), $a->id );
				} else {
					Db::query( 'UPDATE %i SET status = %d, open_slot = 1, ends_at = %s, grace_ends_at = NULL, reminded = 0, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), AssignmentStatus::ACTIVE->value, $ends_at, Transaction::now(), $a->id );
				}
				( new EventWriter() )->record( new Event( Verb::PLAN_STATUS_CHANGED, $actor, $a->user_id, 0, 0, $a->org_id, 0, (float) AssignmentStatus::ACTIVE->value, $a->id ) );
				self::status_hook( $a->id, AssignmentStatus::ACTIVE, $a->org_id, $a->user_id );
			}
		);
		if ( $a->org_id > 0 ) {
			if ( $lapsed ) {
				$this->restore( $a->id );
			}
		} elseif ( null !== $plan ) {
			Transaction::run(
				function () use ( $a, $plan, $ends_at, $actor ): void {
					Services::people()->lock( $a->user_id );
					$this->grant_courses( $plan, $a->user_id, $ends_at, $actor );
					Db::query( 'DELETE FROM %i WHERE assignment_id = %d', Db::table( 'plan_suspensions' ), $a->id );
				}
			);
		}
		return Services::plan_repo()->assignment( $a->id );
	}

	public function set_seats( int $assignment_id, ?int $seats, Actor $actor ): PlanAssignment {
		PlanService::authorize( $actor );
		$a = $this->assignment( $assignment_id );
		if ( $a->org_id <= 0 || ! $a->is_open() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		if ( null !== $seats && ( $seats < 0 || $seats > 1000000 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
		}
		Transaction::run(
			static function () use ( $a, $seats, $actor ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'orgs' ), $a->org_id );
				Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $a->id );
				self::check_seats( $seats, self::seats_in_use_locked( $a->org_id ) );
				if ( null === $seats ) {
					Db::query( 'UPDATE %i SET seats = NULL, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), Transaction::now(), $a->id );
				} else {
					Db::query( 'UPDATE %i SET seats = %d, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), $seats, Transaction::now(), $a->id );
				}
				if ( AssignmentStatus::PENDING !== $a->status ) {
					self::write_seat_limit( $a->org_id, $seats );
				}
				( new EventWriter() )->record( new Event( Verb::PLAN_ASSIGNED, $actor, 0, 0, 0, $a->org_id, 0, (float) $a->plan_id, $a->id ) );
			}
		);
		Services::org_repo()->forget( $a->org_id );
		return Services::plan_repo()->assignment( $a->id );
	}

	public function cancel( int $assignment_id, Actor $actor ): PlanAssignment {
		PlanService::authorize( $actor );
		$a = $this->assignment( $assignment_id );
		if ( ! $a->is_open() ) {
			return $a;
		}
		Transaction::run(
			function () use ( $a, $actor ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $a->id );
				$this->set_status_locked( $a->id, AssignmentStatus::CANCELLED, $actor );
			}
		);
		if ( AssignmentStatus::PENDING !== $a->status ) {
			$this->suspend_access( $a->id );
		}
		return Services::plan_repo()->assignment( $a->id );
	}

	public function end_now( int $assignment_id, Actor $actor ): PlanAssignment {
		PlanService::authorize( $actor );
		$a = $this->assignment( $assignment_id );
		if ( AssignmentStatus::PENDING === $a->status ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		if ( AssignmentStatus::ACTIVE !== $a->status ) {
			return $a;
		}
		$now   = Clock::now();
		$ended = (bool) Transaction::run(
			static function () use ( $a, $now ): bool {
			$status = (int) Db::value( 'SELECT status FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $a->id );
				if ( AssignmentStatus::ACTIVE->value !== $status ) {
					return false;
				}
				Db::query( 'UPDATE %i SET ends_at = %s, reminded = %d, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), $now, array_sum( PlanLifecycle::REMINDERS ), Transaction::now(), $a->id );
				return true;
			}
		);
		if ( $ended ) {
			$days = PlanLifecycle::grace_days();
			$this->enter_grace( $a->id, gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) + $days * DAY_IN_SECONDS ), self::internal( $actor ) );
			if ( 0 === $days ) {
				$this->lapse( $a->id, self::internal( $actor ) );
			}
		}
		return Services::plan_repo()->assignment( $a->id );
	}

	public function set_source( int $assignment_id, AssignmentSource|string $source, string $source_ref, Actor $actor ): PlanAssignment {
		PlanService::authorize( $actor );
		$a      = $this->assignment( $assignment_id );
		$source = $source instanceof AssignmentSource ? $source : AssignmentSource::from_slug( $source );
		if ( null === $source ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'source' ) );
		}
		$ref = substr( sanitize_text_field( $source_ref ), 0, 64 );
		if ( $a->source === $source && $a->source_ref === $ref ) {
			return $a;
		}
		Transaction::run(
			static function () use ( $a, $source, $ref, $actor ): void {
			Db::query( 'UPDATE %i SET source = %d, source_ref = %s, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), $source->value, $ref, Transaction::now(), $a->id );
				( new EventWriter() )->record( new Event( Verb::PLAN_ASSIGNED, $actor, $a->user_id, 0, 0, $a->org_id, 0, (float) $a->plan_id, $a->id ) );
			}
		);
		return Services::plan_repo()->assignment( $a->id );
	}

	public function enter_grace( int $assignment_id, string $grace_ends_at, Actor $actor ): bool {
		return (bool) Transaction::run(
			static function () use ( $assignment_id, $grace_ends_at, $actor ): bool {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $assignment_id );
				if ( null === $row ) {
					return false;
				}
				$a = PlanAssignment::from_row( $row );
				if ( AssignmentStatus::ACTIVE !== $a->status || null === $a->ends_at || $a->ends_at > Clock::now() ) {
					return false;
				}
				Db::query( 'UPDATE %i SET status = %d, grace_ends_at = %s, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), AssignmentStatus::GRACE->value, $grace_ends_at, Transaction::now(), $a->id );
				( new EventWriter() )->record( new Event( Verb::PLAN_STATUS_CHANGED, $actor, $a->user_id, 0, 0, $a->org_id, 0, (float) AssignmentStatus::GRACE->value, $a->id ) );
				self::status_hook( $a->id, AssignmentStatus::GRACE, $a->org_id, $a->user_id );
				return true;
			}
		);
	}

	public function lapse( int $assignment_id, Actor $actor ): int {
		$lapsed = (bool) Transaction::run(
			function () use ( $assignment_id, $actor ): bool {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $assignment_id );
				if ( null === $row ) {
					return false;
				}
				$a = PlanAssignment::from_row( $row );
				if ( AssignmentStatus::GRACE !== $a->status || null === $a->grace_ends_at || $a->grace_ends_at > Clock::now() ) {
					return false;
				}
				$this->set_status_locked( $a->id, AssignmentStatus::LAPSED, $actor );
				return true;
			}
		);
		return $lapsed ? (int) Services::grants()->expiring( fn(): int => $this->suspend_access( $assignment_id ) ) : 0;
	}

	public function suspend_access( int $assignment_id ): int {
		$a       = $this->assignment( $assignment_id );
		$courses = Services::plan_repo()->course_ids( $a->plan_id );
		if ( array() === $courses || $a->is_open() ) {
			return 0;
		}
		global $wpdb;
		$sql   = $a->org_id > 0
			? SqlPart::of( 'SELECT /* outside-tx */ id, user_id, course_id, sources FROM %i WHERE org_id = %d AND revoked_at IS NULL AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY user_id, course_id', array_merge( array( Db::table( 'grants' ), $a->org_id ), $courses ) )
			: SqlPart::of( 'SELECT /* outside-tx */ id, user_id, course_id, sources FROM %i WHERE org_id = 0 AND user_id = %d AND revoked_at IS NULL AND ( sources & %d ) <> 0 AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY user_id, course_id', array_merge( array( Db::table( 'grants' ), $a->user_id, GrantSource::PLAN->value ), $courses ) );
		$users = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$users[ (int) $row['user_id'] ][] = $row;
		}
		$count = 0;
		foreach ( $users as $user_id => $rows ) {
			$count += (int) Transaction::run(
				static function () use ( $a, $user_id, $rows ): int {
					global $wpdb;
					$now    = Transaction::now();
					$values = array();
					$ids    = array();
					foreach ( $rows as $row ) {
						$bits     = $a->org_id > 0 ? (int) $row['sources'] : GrantSource::PLAN->value;
						$values[] = SqlPart::of( '(%d, %d, %d, %d, %d, %d, %s)', $a->id, (int) $row['id'], $a->org_id, $user_id, (int) $row['course_id'], $bits, $now );
						$ids[]    = (int) $row['course_id'];
					}
					Db::query( SqlPart::of( 'INSERT INTO %i (assignment_id, grant_id, org_id, user_id, course_id, sources, suspended_at) VALUES ', Db::table( 'plan_suspensions' ) )->add( SqlPart::join( ', ', $values )->add( ' ON DUPLICATE KEY UPDATE sources = sources | VALUES(sources)' ) ) );
					$results = Services::grants()->revoke_many( $a->org_id, $user_id, $ids, $a->org_id > 0 ? null : GrantSource::PLAN, Actor::job() );
					return count( array_filter( $results, static fn( $r ): bool => $r->changed() ) );
				}
			);
		}
		return $count;
	}

	public function restore( int $assignment_id ): int {
		global $wpdb;
		$a     = $this->assignment( $assignment_id );
		$users = array();
		foreach ( Db::rows( 'SELECT /* outside-tx */ user_id, course_id, sources FROM %i WHERE assignment_id = %d ORDER BY user_id, course_id', Db::table( 'plan_suspensions' ), $assignment_id ) as $row ) {
			foreach ( GrantSource::cases() as $source ) {
				if ( GrantSource::STAFF !== $source && 0 !== ( (int) $row['sources'] & $source->value ) ) {
					$users[ (int) $row['user_id'] ][ $source->value ][] = (int) $row['course_id'];
				}
			}
		}
		$restored = 0;
		foreach ( $users as $user_id => $by_source ) {
			foreach ( $by_source as $bit => $courses ) {
				try {
					$results = Services::grants()->grant_many( $a->org_id, $user_id, $courses, GrantSource::from( $bit ), Actor::job(), null, true );
					foreach ( $results as $result ) {
						$restored += $result->changed() ? 1 : 0;
					}
				} catch ( DomainError $e ) {
					unset( $e );
				}
			}
		}
		Transaction::run(
			static function () use ( $assignment_id ): void {
				Db::query( 'DELETE FROM %i WHERE assignment_id = %d', Db::table( 'plan_suspensions' ), $assignment_id );
			}
		);
		return $restored;
	}

	private function assignment( int $assignment_id ): PlanAssignment {
		$a = Services::plan_repo()->assignment( $assignment_id );
		if ( null === $a ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $a;
	}

	private function plan( int $plan_id, PlanKind $kind ): Plan {
		$plan = Services::plan_repo()->get( $plan_id );
		if ( null === $plan ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $kind !== $plan->kind ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
		}
		if ( ! $plan->assignable() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'plan' ) );
		}
		return $plan;
	}

	private function options( Plan $plan, array $options ): array {
		$source = $options['source'] ?? AssignmentSource::MANUAL;
		$source = $source instanceof AssignmentSource ? $source : ( AssignmentSource::tryFrom( (int) $source ) ?? AssignmentSource::MANUAL );
		$starts = isset( $options['starts_at'] ) && is_string( $options['starts_at'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $options['starts_at'] ) ? $options['starts_at'] : Clock::now();
		$ends   = array_key_exists( 'ends_at', $options ) ? $options['ends_at'] : $plan->term_end( $starts );
		if ( null !== $ends && ( ! is_string( $ends ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $ends ) || $ends <= $starts ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'ends_at' ) );
		}
		$seats = array_key_exists( 'seats', $options ) ? ( null === $options['seats'] ? null : (int) $options['seats'] ) : $plan->seat_limit;
		if ( null !== $seats && ( $seats < 0 || $seats > 1000000 ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'seats' ) );
		}
		return array(
			'source'     => $source,
			'source_ref' => substr( sanitize_text_field( (string) ( $options['source_ref'] ?? '' ) ), 0, 64 ),
			'starts_at'  => $starts,
			'ends_at'    => $ends,
			'seats'      => $seats,
		);
	}

	private function import_template( Plan $plan, int $org_id, Actor $actor, string $confirm ): ChangeResult {
		$actor  = self::internal( $actor );
		$active = array();
		foreach ( Services::course_repo()->get_many( Services::plan_repo()->course_ids( $plan->id ) ) as $course ) {
			if ( $course->is_active() ) {
				$active[] = $course->id;
			}
		}
		if ( array() !== $active ) {
			Services::catalogue()->add( $org_id, $active, $actor );
		}
		if ( $plan->access_template_id <= 0 ) {
			return ChangeResult::none();
		}
		$master   = Services::access_rule_repo()->template( $plan->access_template_id );
		$instance = null;
		foreach ( Services::access_rule_repo()->templates( $org_id ) as $template ) {
			if ( $template->source_id === $plan->access_template_id ) {
				$instance = $template;
			}
		}
		$change = ChangeResult::none();
		if ( null === $instance ) {
			$instance = Services::access_templates()->create_instance( $org_id, null === $master ? __( 'Plan', 'rooster-lms' ) : $master->name, $plan->access_template_id, $actor );
		} else {
			$change = Services::access_templates()->resync_from_master( $instance->id, $actor, $confirm );
			if ( $change->needs_confirmation ) {
				return $change;
			}
		}
		$activated = Services::access_templates()->set_active( $org_id, $instance->id, $actor, $confirm );
		return $activated->needs_confirmation ? $activated : $change->plus( $activated );
	}

	private function grant_courses( Plan $plan, int $user_id, ?string $ends_at, Actor $actor ): void {
		$courses = Services::plan_repo()->course_ids( $plan->id );
		if ( array() === $courses ) {
			return;
		}
		foreach ( Services::grants()->grant_many( 0, $user_id, $courses, GrantSource::PLAN, self::internal( $actor ) ) as $result ) {
			Services::grants()->apply_expiry( $result, $ends_at );
		}
	}

	private static function internal( Actor $actor ): Actor {
		return $actor->is_trusted() ? $actor : Actor::staff( $actor->user_id );
	}

	private function insert( int $plan_id, int $org_id, int $user_id, AssignmentStatus $status, array $o, Actor $actor ): int {
		$now = Transaction::now();
		Db::query( 'INSERT INTO %i (plan_id, org_id, user_id, status, open_slot, source, source_ref, starts_at, created_by, created_at, updated_at) VALUES (%d, %d, %d, %d, 1, %d, %s, %s, %d, %s, %s)', Db::table( 'plan_assignments' ), $plan_id, $org_id, $user_id, $status->value, $o['source']->value, $o['source_ref'], $o['starts_at'], $actor->user_id, $now, $now );
		$id = Db::insert_id();
		if ( null !== $o['ends_at'] ) {
			Db::query( 'UPDATE %i SET ends_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), $o['ends_at'], $id );
		}
		if ( $org_id > 0 && null !== $o['seats'] ) {
			Db::query( 'UPDATE %i SET seats = %d WHERE id = %d', Db::table( 'plan_assignments' ), $o['seats'], $id );
		}
		( new EventWriter() )->record( new Event( Verb::PLAN_ASSIGNED, $actor, $user_id, 0, 0, $org_id, 0, (float) $plan_id, $id ) );
		Transaction::after_commit(
			static function () use ( $id, $plan_id, $org_id, $user_id ): void {
				do_action( 'rooster_lms_plan_assigned', $id, $plan_id, $org_id, $user_id );
			}
		);
		return $id;
	}

	private function set_status_locked( int $assignment_id, AssignmentStatus $status, Actor $actor ): void {
		$row  = Db::row( 'SELECT org_id, user_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'plan_assignments' ), $assignment_id );
		$open = in_array( $status, array( AssignmentStatus::PENDING, AssignmentStatus::ACTIVE, AssignmentStatus::GRACE ), true );
		if ( $open ) {
			Db::query( 'UPDATE %i SET status = %d, open_slot = 1, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), $status->value, Transaction::now(), $assignment_id );
		} else {
			Db::query( 'UPDATE %i SET status = %d, open_slot = NULL, updated_at = %s WHERE id = %d', Db::table( 'plan_assignments' ), $status->value, Transaction::now(), $assignment_id );
		}
		$org_id  = (int) ( $row['org_id'] ?? 0 );
		$user_id = (int) ( $row['user_id'] ?? 0 );
		( new EventWriter() )->record( new Event( Verb::PLAN_STATUS_CHANGED, $actor, $user_id, 0, 0, $org_id, 0, (float) $status->value, $assignment_id ) );
		self::status_hook( $assignment_id, $status, $org_id, $user_id );
	}

	private static function status_hook( int $assignment_id, AssignmentStatus $status, int $org_id, int $user_id ): void {
		Transaction::after_commit(
			static function () use ( $assignment_id, $status, $org_id, $user_id ): void {
				do_action( 'rooster_lms_plan_status_changed', $assignment_id, $status->slug(), $org_id, $user_id );
			}
		);
	}

	private static function check_seats( ?int $seats, int $in_use ): void {
		if ( null !== $seats && $seats < $in_use ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'seats',
					'in_use' => $in_use,
				)
			);
		}
	}

	private static function seats_in_use_locked( int $org_id ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND left_at IS NULL AND ( roles & %d ) <> 0 LOCK IN SHARE MODE', Db::table( 'org_members' ), $org_id, MemberRole::LEARNER->value );
	}

	private static function write_seat_limit( int $org_id, ?int $seats ): void {
		if ( null === $seats ) {
			Db::query( 'UPDATE %i SET seat_limit = NULL, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), Transaction::now(), $org_id );
		} else {
			Db::query( 'UPDATE %i SET seat_limit = %d, updated_at = %s WHERE id = %d', Db::table( 'orgs' ), $seats, Transaction::now(), $org_id );
		}
	}
}
