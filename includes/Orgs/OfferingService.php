<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Names;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class OfferingService {

	public const USED_OPTION = 'rooster_lms_offerings_used';

	public const MAX_ROSTER = 5000;

	public const INLINE_ROSTER = 200;

	public static function used(): bool {
		$all = wp_load_alloptions();
		return ! empty( $all[ self::USED_OPTION ] );
	}

	public static function mark_used(): void {
		if ( ! self::used() ) {
			update_option( self::USED_OPTION, 1, true );
		}
	}

	public function create( int $org_id, int $unit_id, int $course_id, int $cohort_id, int $period_id, int $stage_id, string $name, string $starts_at, string $ends_at, Actor $actor, int $run_id = 0, ?bool &$created = null ): Offering {
		$created = false;
		Authorize::org_write( $actor, $org_id );
		if ( $period_id < 0 || $stage_id < 0 || $cohort_id < 0 || $unit_id < 0 || $run_id < 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'period' ) );
		}
		$name  = self::name( $name );
		$dates = self::dates( $starts_at, $ends_at );
		if ( null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $course_id <= 0 || null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		if ( Services::course_repo()->get( $course_id )->is_archived() ) {
			DomainError::raise( ErrorCode::COURSE_NOT_ACTIVE );
		}
		if ( ! ( Services::catalogue_repo()->contains( $org_id, array( $course_id ) )[ $course_id ] ?? false ) ) {
			DomainError::raise( ErrorCode::NOT_IN_CATALOGUE );
		}
		if ( $cohort_id > 0 ) {
			Services::cohort_repo()->forget();
			$cohort = Services::cohort_repo()->get( $cohort_id );
			if ( null === $cohort || $cohort->org_id !== $org_id ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( ! $cohort->is_active() ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
			}
			if ( ! $cohort->is_programme() && $cohort->course_id !== $course_id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cohort_course' ) );
			}
		}
		$unit_id  = self::unit( $org_id, $unit_id );
		$offering = Transaction::run(
			static function () use ( $org_id, $unit_id, $course_id, $cohort_id, $period_id, $stage_id, $name, $dates, $actor, $run_id ): array {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d AND status <> %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $cohort_id > 0 ) {
					$state = Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'cohorts' ), $cohort_id );
					if ( null === $state ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					if ( Cohort::ACTIVE !== (int) $state ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
					}
				}
				$found = Db::row( 'SELECT * FROM %i WHERE org_id = %d AND course_id = %d AND cohort_id = %d AND period_id = %d FOR UPDATE', Db::table( 'offerings' ), $org_id, $course_id, $cohort_id, $period_id );
				if ( null !== $found ) {
					$existing = Offering::from_row( $found );
					if ( Offering::ARCHIVED === $existing->state ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason'      => 'archived_exists',
								'offering_id' => $existing->id,
							)
						);
					}
					return array( $existing, false );
				}
				$now = Transaction::now();
				Db::query( 'INSERT INTO %i (org_id, unit_id, course_id, cohort_id, period_id, stage_id, name, starts_at, ends_at, state, run_id, created_by, created_at, updated_at) VALUES (%d, %d, %d, %d, %d, %d, %s, %s, %s, %d, %d, %d, %s, %s)', Db::table( 'offerings' ), $org_id, $unit_id, $course_id, $cohort_id, $period_id, $stage_id, $name, $dates[0], $dates[1], Offering::OPEN, $run_id, max( 0, $actor->user_id ), $now, $now );
				$id = Db::insert_id();
				( new EventWriter() )->record( new Event( Verb::OFFERING_CHANGED, $actor, 0, $course_id, 0, $org_id, 0, 1.0, $id ) );
				Transaction::after_commit(
					static function () use ( $id, $org_id, $course_id, $cohort_id, $period_id ): void {
						OfferingService::mark_used();
						do_action( 'rooster_lms_offering_opened', $id, $org_id, $course_id, $cohort_id, $period_id );
					}
				);
				return array( new Offering( $id, $org_id, $unit_id, $course_id, $cohort_id, $period_id, $stage_id, $name, $dates[0], $dates[1], Offering::OPEN, null, $run_id, max( 0, $actor->user_id ), $now, $now ), true );
			}
		);
		$created  = $offering[1];
		Services::offering_repo()->prime( $offering[0] );
		return $offering[0];
	}

	public function close( int $id, Actor $actor ): Offering {
		$old = $this->existing( $id );
		Authorize::org_write( $actor, $old->org_id );
		$result = Transaction::run(
			static function () use ( $id, $actor ): array {
			$o = self::locked( $id );
				if ( Offering::ARCHIVED === $o->state ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
				}
				if ( Offering::OPEN !== $o->state ) {
					return array( $o, false );
				}
				$now = Transaction::now();
				Db::query( 'UPDATE %i SET state = %d, closed_at = %s, updated_at = %s WHERE id = %d', Db::table( 'offerings' ), Offering::CLOSED, $now, $now, $id );
				( new EventWriter() )->record( new Event( Verb::OFFERING_CHANGED, $actor, 0, $o->course_id, 0, $o->org_id, 0, 2.0, $id ) );
				Transaction::after_commit(
					static function () use ( $o ): void {
						do_action( 'rooster_lms_offering_closed', $o->id, $o->org_id, $o->course_id, $o->cohort_id, $o->period_id );
					}
				);
				return array( self::with( $o, Offering::CLOSED, $now, $now ), true );
			}
		);
		return $this->after_write( $result[0] );
	}

	public function reopen( int $id, Actor $actor ): Offering {
		$old = $this->existing( $id );
		Authorize::org_write( $actor, $old->org_id );
		$result = Transaction::run(
			static function () use ( $id, $actor ): array {
			$o = self::locked( $id );
				if ( Offering::ARCHIVED === $o->state ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
				}
				if ( Offering::CLOSED !== $o->state ) {
					return array( $o, false );
				}
				$now = Transaction::now();
				Db::query( 'UPDATE %i SET state = %d, closed_at = NULL, updated_at = %s WHERE id = %d', Db::table( 'offerings' ), Offering::OPEN, $now, $id );
				( new EventWriter() )->record( new Event( Verb::OFFERING_CHANGED, $actor, 0, $o->course_id, 0, $o->org_id, 0, 3.0, $id ) );
				self::updated_after_commit( $o, 'reopened' );
				return array( self::with( $o, Offering::OPEN, null, $now ), true );
			}
		);
		return $this->after_write( $result[0] );
	}

	public function archive( int $id, Actor $actor, bool $force = false ): Offering {
		$old = $this->existing( $id );
		Authorize::org_write( $actor, $old->org_id );
		$force  = $force && ( $actor->is_trusted() || $actor->is_site_admin() );
		$result = Transaction::run(
			static function () use ( $id, $actor, $force ): array {
			$o = self::locked( $id );
				if ( Offering::ARCHIVED === $o->state ) {
					return array( $o, false );
				}
				$active = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE offering_id = %d AND status = %d LOCK IN SHARE MODE', Db::table( 'offering_enrolments' ), $id, OfferingEnrolment::ACTIVE );
				if ( $active > 0 && ! $force ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason'   => 'has_learners',
							'learners' => $active,
						)
					);
				}
				$now = Transaction::now();
				Db::query( 'UPDATE %i SET state = %d, closed_at = COALESCE(closed_at, %s), updated_at = %s WHERE id = %d', Db::table( 'offerings' ), Offering::ARCHIVED, $now, $now, $id );
				( new EventWriter() )->record( new Event( Verb::OFFERING_CHANGED, $actor, 0, $o->course_id, 0, $o->org_id, 0, 4.0, $id ) );
				self::updated_after_commit( $o, 'archived' );
				return array( self::with( $o, Offering::ARCHIVED, $o->closed_at ?? $now, $now ), true );
			}
		);
		return $this->after_write( $result[0] );
	}

	public function restore( int $id, Actor $actor ): Offering {
		$old = $this->existing( $id );
		Authorize::org_write( $actor, $old->org_id );
		$org_id = $old->org_id;
		$result = Transaction::run(
			static function () use ( $id, $actor, $org_id ): array {
			CohortService::lock_org_for_restore( $org_id );
				$o = self::locked( $id );
				if ( $org_id !== $o->org_id ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( Offering::ARCHIVED !== $o->state ) {
					return array( $o, false );
				}
				$now = Transaction::now();
				Db::query( 'UPDATE %i SET state = %d, closed_at = COALESCE(closed_at, %s), updated_at = %s WHERE id = %d', Db::table( 'offerings' ), Offering::CLOSED, $now, $now, $id );
				( new EventWriter() )->record( new Event( Verb::OFFERING_CHANGED, $actor, 0, $o->course_id, 0, $o->org_id, 0, 6.0, $id ) );
				self::updated_after_commit( $o, 'restored' );
				return array( self::with( $o, Offering::CLOSED, $o->closed_at ?? $now, $now ), true );
			}
		);
		return $this->after_write( $result[0] );
	}

	public function delete( int $id, Actor $actor ): void {
		$old = $this->existing( $id );
		Authorize::org_write( $actor, $old->org_id );
		Transaction::run(
			static function () use ( $id, $actor ): void {
			$o        = self::locked( $id );
				$learners = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE offering_id = %d LOCK IN SHARE MODE', Db::table( 'offering_enrolments' ), $id );
				Uses::refuse(
					'' !== $o->name ? $o->name : (string) ( Services::posts()->titles( ObjectType::COURSE, array( $o->course_id ), Names::display_language() )[ $o->course_id ]['title'] ?? '#' . $o->id ),
					Uses::of(
						Uses::OFFERING,
						$id,
						array(
							/* translators: %s: number of learners, current or withdrawn. */
							Uses::line( sprintf( _n( 'joined by %s learner', 'joined by %s learners', $learners, 'rooster-lms' ), number_format_i18n( $learners ) ), $learners ),
						)
					)
				);
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'offerings' ), $id );
				Uses::deleted( Uses::OFFERING, $id );
				( new EventWriter() )->record( new Event( Verb::OFFERING_CHANGED, $actor, 0, $o->course_id, 0, $o->org_id, 0, 7.0, $id ) );
			}
		);
		Services::offering_repo()->forget();
		Services::gate()->forget();
	}

	public function update( int $id, string $name, string $starts_at, string $ends_at, Actor $actor ): Offering {
		$old = $this->existing( $id );
		Authorize::org_write( $actor, $old->org_id );
		$name   = self::name( $name );
		$dates  = self::dates( $starts_at, $ends_at );
		$result = Transaction::run(
			static function () use ( $id, $name, $dates, $actor ): array {
			$o       = self::locked( $id );
				$renamed = $o->name !== $name;
				$moved   = $o->starts_at !== $dates[0] || $o->ends_at !== $dates[1];
				if ( ! $renamed && ! $moved ) {
					return array( $o, false );
				}
				$now = Transaction::now();
				Db::query( 'UPDATE %i SET name = %s, starts_at = %s, ends_at = %s, updated_at = %s WHERE id = %d', Db::table( 'offerings' ), $name, $dates[0], $dates[1], $now, $id );
				( new EventWriter() )->record( new Event( Verb::OFFERING_CHANGED, $actor, 0, $o->course_id, 0, $o->org_id, 0, 5.0, $id ) );
				if ( $renamed ) {
					self::updated_after_commit( $o, 'name' );
				}
				if ( $moved ) {
					self::updated_after_commit( $o, 'dates' );
				}
				return array( new Offering( $o->id, $o->org_id, $o->unit_id, $o->course_id, $o->cohort_id, $o->period_id, $o->stage_id, $name, $dates[0], $dates[1], $o->state, $o->closed_at, $o->run_id, $o->created_by, $o->created_at, $now ), true );
			}
		);
		return $this->after_write( $result[0] );
	}

	public function enrol( int $offering_id, int $user_id, Actor $actor, int $run_id = 0, ?string &$outcome = null, bool $move = false ): OfferingEnrolment {
		$outcome  = '';
		$offering = $this->existing( $offering_id );
		Authorize::org_write( $actor, $offering->org_id );
		return $this->enrol_in( $offering, $user_id, $actor, $run_id, $outcome, $move );
	}

	public function enrol_many( int $offering_id, array $user_ids, Actor $actor, int $run_id = 0, bool $move = false ): array {
		$offering = $this->existing( $offering_id );
		Authorize::org_write( $actor, $offering->org_id );
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		cache_users( $ids );
		if ( ! $actor->is_trusted() && ! $actor->is_site_admin() ) {
			ProtectedAccounts::prime( $ids );
		}
		$out = array();
		foreach ( $ids as $user_id ) {
			$outcome = '';
			try {
				$row             = $this->enrol_in( $offering, $user_id, $actor, $run_id, $outcome, $move );
				$out[ $user_id ] = array(
					'row'     => $row,
					'outcome' => $outcome,
					'reason'  => '',
				);
			} catch ( DomainError $e ) {
				$reason          = $e->data['reason'] ?? '';
				$out[ $user_id ] = array(
					'row'     => null,
					'outcome' => 'refused',
					'reason'  => is_string( $reason ) && '' !== $reason ? $reason : str_replace( 'rooster_lms_', '', $e->error->value ),
				);
			}
		}
		return $out;
	}

	private function enrol_in( Offering $offering, int $user_id, Actor $actor, int $run_id, ?string &$outcome, bool $move ): OfferingEnrolment {
		$outcome = '';
		if ( $user_id <= 0 || null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ! $actor->is_site_admin() ) {
			ProtectedAccounts::assert_manageable( $user_id, $actor );
		}
		$result  = Transaction::run(
			static function () use ( $offering, $user_id, $actor, $run_id, $move ): array {
			Services::people()->lock( $user_id );
				self::assert_member( $offering->org_id, $user_id );
				$ids    = array_map( 'intval', Db::col( 'SELECT offering_id FROM %i WHERE user_id = %d AND course_id = %d LOCK IN SHARE MODE', Db::table( 'offering_enrolments' ), $user_id, $offering->course_id ) );
				$ids    = array_values( array_unique( array_merge( array( $offering->id ), $ids ) ) );
				$states = array();
				$orgs   = array();
				foreach ( Db::rows( 'SELECT id, org_id, state FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id LOCK IN SHARE MODE', array_merge( array( Db::table( 'offerings' ) ), $ids ) ) as $row ) {
					$states[ (int) $row['id'] ] = (int) $row['state'];
					$orgs[ (int) $row['id'] ]   = (int) $row['org_id'];
				}
				if ( ! isset( $states[ $offering->id ] ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( Offering::OPEN !== $states[ $offering->id ] ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offering_closed' ) );
				}
				$enrolment = Db::row( 'SELECT id, status, cycle FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $offering->course_id );
				if ( null === $enrolment || EnrolmentStatus::ACTIVE->value !== (int) $enrolment['status'] ) {
					DomainError::raise( ErrorCode::NOT_ENROLLED, array( 'reason' => AccessReason::NOT_ENROLLED->value ) );
				}
				$cycle  = (int) $enrolment['cycle'];
				$here   = null;
				$active = null;
				$held   = false;
				foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d ORDER BY cycle, id FOR UPDATE', Db::table( 'offering_enrolments' ), $user_id, $offering->course_id ) as $row ) {
					$oe = OfferingEnrolment::from_row( $row );
					if ( $oe->offering_id === $offering->id ) {
						$here = $oe;
					}
					if ( $oe->cycle === $cycle ) {
						$held   = true;
						$active = $oe->is_active() ? $oe : $active;
					}
				}
				$movable = $move && null !== $active && $active->offering_id !== $offering->id && Offering::OPEN === ( $states[ $active->offering_id ] ?? 0 );
				if ( null !== $here ) {
					if ( $here->is_active() || $here->cycle !== $cycle ) {
						return array( $here, 'unchanged' );
					}
					self::assert_steering( $offering, $user_id, $actor, $cycle, null, $active, $orgs );
					if ( null !== $active && ! $movable ) {
						DomainError::raise(
							ErrorCode::INVALID,
							array(
								'reason'      => 'in_other_offering',
								'offering_id' => $active->offering_id,
							)
						);
					}
					if ( null !== $active ) {
						self::withdraw_locked( $active, $orgs[ $active->offering_id ], $actor );
					}
					Db::query( 'UPDATE %i SET status = %d, left_at = NULL WHERE id = %d', Db::table( 'offering_enrolments' ), OfferingEnrolment::ACTIVE, $here->id );
					( new EventWriter() )->record( new Event( Verb::OFFERING_ENROLLED, $actor, $user_id, $offering->course_id, 0, $offering->org_id, $cycle, 1.0, $here->id ) );
					self::enrolment_changed( $here->id, $offering->id, $user_id, $offering->course_id, $cycle, 1 );
					return array( new OfferingEnrolment( $here->id, $here->offering_id, $user_id, $here->course_id, $cycle, OfferingEnrolment::ACTIVE, $here->joined_at, null, $here->added_by, $here->run_id ), null === $active ? 'reactivated' : 'transferred' );
				}
				$progress_row = Db::row( 'SELECT status, steer_org_id FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $offering->course_id, $cycle );
				$progress     = null === $progress_row ? null : $progress_row['status'];
				if ( ProgressStatus::COMPLETED->value !== (int) $progress && ( null === $active || $movable ) ) {
					self::assert_steering( $offering, $user_id, $actor, $cycle, true, $active, $orgs );
					if ( null !== $active ) {
						self::withdraw_locked( $active, $orgs[ $active->offering_id ], $actor );
					}
					$now = Transaction::now();
					Db::query( 'INSERT INTO %i (offering_id, user_id, course_id, cycle, status, joined_at, added_by, run_id) VALUES (%d, %d, %d, %d, %d, %s, %d, %d)', Db::table( 'offering_enrolments' ), $offering->id, $user_id, $offering->course_id, $cycle, OfferingEnrolment::ACTIVE, $now, max( 0, $actor->user_id ), $run_id );
					$id = Db::insert_id();
					( new EventWriter() )->record( new Event( Verb::OFFERING_ENROLLED, $actor, $user_id, $offering->course_id, 0, $offering->org_id, $cycle, 1.0, $id ) );
					self::enrolment_changed( $id, $offering->id, $user_id, $offering->course_id, $cycle, 1 );
					return array( new OfferingEnrolment( $id, $offering->id, $user_id, $offering->course_id, $cycle, OfferingEnrolment::ACTIVE, $now, null, max( 0, $actor->user_id ), $run_id ), $held ? 'transferred' : 'continued' );
				}
				$opened = Services::progress()->open_cycle_locked( $user_id, $offering->course_id, $actor, $offering->id, $run_id, $offering->org_id );
				return array( new OfferingEnrolment( $opened['offering_enrolment_id'], $offering->id, $user_id, $offering->course_id, $opened['cycle'], OfferingEnrolment::ACTIVE, Transaction::now(), null, max( 0, $actor->user_id ), $run_id ), 'repeated' );
			}
		);
		$outcome = $result[1];
		$this->forget_learner( $user_id );
		return $result[0];
	}

	private static function withdraw_locked( OfferingEnrolment $row, int $org_id, Actor $actor ): void {
		Db::query( 'UPDATE %i SET status = %d, left_at = %s WHERE id = %d', Db::table( 'offering_enrolments' ), OfferingEnrolment::WITHDRAWN, Transaction::now(), $row->id );
		( new EventWriter() )->record( new Event( Verb::OFFERING_ENROLLED, $actor, $row->user_id, $row->course_id, 0, $org_id, $row->cycle, 0.0, $row->id ) );
		self::enrolment_changed( $row->id, $row->offering_id, $row->user_id, $row->course_id, $row->cycle, 0 );
	}

	public function withdraw( int $offering_id, int $user_id, Actor $actor ): bool {
		$offering = $this->existing( $offering_id );
		Authorize::org_write( $actor, $offering->org_id );
		if ( $user_id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_trusted() && ! $actor->is_site_admin() ) {
			ProtectedAccounts::assert_manageable( $user_id, $actor );
		}
		$changed = (bool) Transaction::run(
			static function () use ( $offering, $user_id, $actor ): bool {
			Services::people()->lock( $user_id );
				if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'offerings' ), $offering->id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$row = Db::row( 'SELECT * FROM %i WHERE offering_id = %d AND user_id = %d FOR UPDATE', Db::table( 'offering_enrolments' ), $offering->id, $user_id );
				if ( null === $row || OfferingEnrolment::ACTIVE !== (int) $row['status'] ) {
					return false;
				}
				$oe = OfferingEnrolment::from_row( $row );
				Db::query( 'UPDATE %i SET status = %d, left_at = %s WHERE id = %d', Db::table( 'offering_enrolments' ), OfferingEnrolment::WITHDRAWN, Transaction::now(), $oe->id );
				( new EventWriter() )->record( new Event( Verb::OFFERING_ENROLLED, $actor, $user_id, $oe->course_id, 0, $offering->org_id, $oe->cycle, 0.0, $oe->id ) );
				self::enrolment_changed( $oe->id, $offering->id, $user_id, $oe->course_id, $oe->cycle, 0 );
				return true;
			}
		);
		$this->forget_learner( $user_id );
		return $changed;
	}

	public static function withdraw_all_in_org( int $org_id, int $user_id, Actor $actor ): int {
		if ( $org_id <= 0 || $user_id <= 0 || ! self::used() ) {
			return 0;
		}
		$rows = Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND status = %d FOR UPDATE', Db::table( 'offering_enrolments' ), $user_id, OfferingEnrolment::ACTIVE );
		if ( array() === $rows ) {
			return 0;
		}
		$offerings = Services::offering_repo()->get_many( array_map( static fn( array $r ): int => (int) $r['offering_id'], $rows ) );
		$rows      = array_values( array_filter( $rows, static fn( array $r ): bool => isset( $offerings[ (int) $r['offering_id'] ] ) && $offerings[ (int) $r['offering_id'] ]->org_id === $org_id ) );
		if ( array() === $rows ) {
			return 0;
		}
		$ids = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		Db::query( 'UPDATE %i SET status = %d, left_at = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'offering_enrolments' ), OfferingEnrolment::WITHDRAWN, Transaction::now() ), $ids ) );
		$events = array();
		foreach ( $rows as $row ) {
			$oe       = OfferingEnrolment::from_row( $row );
			$events[] = new Event( Verb::OFFERING_ENROLLED, $actor, $user_id, $oe->course_id, 0, $org_id, $oe->cycle, 0.0, $oe->id );
			self::enrolment_changed( $oe->id, $oe->offering_id, $user_id, $oe->course_id, $oe->cycle, 0 );
		}
		( new EventWriter() )->record( ...$events );
		Services::offering_repo()->forget_states( $user_id );
		return count( $rows );
	}

	private static function assert_steering( Offering $offering, int $user_id, Actor $actor, int $cycle, ?bool $open, ?OfferingEnrolment $active, array $orgs ): void {
		$checked = \RoosterLMS\Progress\ProgressService::assert_steering_locked( $user_id, $offering->course_id, $cycle, $actor, $offering->org_id, null, $open );
		if ( $checked && null !== $active && $active->offering_id !== $offering->id && ( $orgs[ $active->offering_id ] ?? 0 ) !== $offering->org_id ) {
			DomainError::raise( ErrorCode::NOT_STEERING );
		}
	}

	public static function withdraw_cycle_locked( int $org_id, int $user_id, int $course_id, int $cycle ): int {
		if ( $org_id <= 0 || $user_id <= 0 || ! self::used() ) {
			return 0;
		}
		$rows = Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d AND status = %d FOR UPDATE', Db::table( 'offering_enrolments' ), $user_id, $course_id, $cycle, OfferingEnrolment::ACTIVE );
		if ( array() === $rows ) {
			return 0;
		}
		$offerings = Services::offering_repo()->get_many( array_map( static fn( array $r ): int => (int) $r['offering_id'], $rows ) );
		$done      = 0;
		foreach ( $rows as $row ) {
			if ( ( $offerings[ (int) $row['offering_id'] ]->org_id ?? 0 ) !== $org_id ) {
				continue;
			}
			self::withdraw_locked( OfferingEnrolment::from_row( $row ), $org_id, Actor::system() );
			++$done;
		}
		if ( $done > 0 ) {
			Services::offering_repo()->forget_states( $user_id );
		}
		return $done;
	}

	public static function assert_member( int $org_id, int $user_id ): void {
		if ( null === Db::row( 'SELECT user_id FROM %i WHERE org_id = %d AND user_id = %d AND left_at IS NULL LOCK IN SHARE MODE', Db::table( 'org_members' ), $org_id, $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_A_MEMBER );
		}
	}

	public static function enrolment_changed( int $id, int $offering_id, int $user_id, int $course_id, int $cycle, int $joined ): void {
		Transaction::after_commit(
			static function () use ( $id, $offering_id, $user_id, $course_id, $cycle, $joined ): void {
				do_action( 'rooster_lms_offering_enrolment_changed', $id, $offering_id, $user_id, $course_id, $cycle, $joined );
			}
		);
	}

	private function existing( int $id ): Offering {
		Services::offering_repo()->forget();
		$offering = Services::offering_repo()->get( $id );
		if ( null === $offering ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $offering;
	}

	private static function locked( int $id ): Offering {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'offerings' ), $id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return Offering::from_row( $row );
	}

	private static function with( Offering $o, int $state, ?string $closed_at, string $now ): Offering {
		return new Offering( $o->id, $o->org_id, $o->unit_id, $o->course_id, $o->cohort_id, $o->period_id, $o->stage_id, $o->name, $o->starts_at, $o->ends_at, $state, $closed_at, $o->run_id, $o->created_by, $o->created_at, $now );
	}

	private static function updated_after_commit( Offering $o, string $what ): void {
		Transaction::after_commit(
			static function () use ( $o, $what ): void {
				do_action( 'rooster_lms_offering_updated', $o->id, $o->org_id, $what );
			}
		);
	}

	private function after_write( Offering $offering ): Offering {
		Services::offering_repo()->forget();
		Services::gate()->forget();
		Services::offering_repo()->prime( $offering );
		return $offering;
	}

	private function forget_learner( int $user_id ): void {
		Services::offering_repo()->forget_states( $user_id );
		Services::enrolment_repo()->forget( $user_id );
		Services::progress_repo()->forget( $user_id );
		Services::gate()->forget();
	}

	public static function unit( int $org_id, int $unit_id ): int {
		if ( $unit_id <= 0 ) {
			return 0;
		}
		Services::org_unit_repo()->forget( $org_id );
		$unit = Services::org_unit_repo()->get( $unit_id );
		if ( null === $unit || $unit->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $unit->is_active() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit' ) );
		}
		return $unit->is_root() ? 0 : $unit->id;
	}

	private static function dates( string $starts_at, string $ends_at ): array {
		$starts = CohortService::utc( $starts_at );
		$ends   = CohortService::utc( $ends_at );
		if ( null === $starts || null === $ends || strcmp( $ends, $starts ) <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'dates' ) );
		}
		return array( $starts, $ends );
	}

	private static function name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
	}
}
