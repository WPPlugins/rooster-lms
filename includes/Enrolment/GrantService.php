<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Stats;
use RoosterLMS\Ledger\StatsBatch;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\Cohort;
use RoosterLMS\Orgs\MemberRole;
use RoosterLMS\Orgs\OrgScope;
use RoosterLMS\Orgs\OrgSettings;
use RoosterLMS\Orgs\OrgStatus;
use RoosterLMS\Progress\ProgressStatus;
use RoosterLMS\Orgs\ProtectedAccounts;

defined( 'ABSPATH' ) || exit;

final class GrantService {

	private static bool $expiring = false;

	public const EXPIRE_BATCH = 200;

	public const EXPIRE_BUDGET = 20.0;

	public const EXPIRE_HOOK = 'rooster_lms_enrolments_expire';

	public function expiring( callable $work ): mixed {
		$was            = self::$expiring;
		self::$expiring = true;
		try {
			return $work();
		} finally {
			self::$expiring = $was;
		}
	}

	public function expire_due( int $after = 0, ?float $budget = null ): int {
		$deadline = microtime( true ) + ( $budget ?? \RoosterLMS\Ledger\UnitStats::budget( self::EXPIRE_BUDGET ) );
		$n        = 0;
		$left     = false;
		do {
			$rows = Db::rows( 'SELECT /* outside-tx */ id, user_id, course_id FROM %i WHERE status = %d AND access_until IS NOT NULL AND access_until <= %s AND id > %d ORDER BY id LIMIT %d', Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value, \RoosterLMS\Core\Clock::now(), $after, self::EXPIRE_BATCH );
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				try {
					$n += (int) $this->expiring( fn(): bool => $this->expire_one( (int) $row['user_id'], (int) $row['course_id'] ) );
				} catch ( \Throwable $e ) {
					unset( $e );
					Services::reset();
				}
				if ( microtime( true ) >= $deadline ) {
					$left = true;
					break 2;
				}
			}
			$left = count( $rows ) === self::EXPIRE_BATCH;
		} while ( $left && microtime( true ) < $deadline );
		if ( $left && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::EXPIRE_HOOK, array( $after ), \RoosterLMS\Jobs\Runs::GROUP, true );
		}
		return $n;
	}

	private static function clear_import_end( int $user_id, array $course_ids, GrantSource|int $source, Actor $actor, string $now ): void {
		$bit = $source instanceof GrantSource ? $source->value : $source;
		if ( GrantSource::IMPORT->value === $bit || $actor->is_import() || array() === $course_ids ) {
			return;
		}
		Db::query( 'UPDATE %i SET access_until = NULL, updated_at = %s WHERE user_id = %d AND access_until IS NOT NULL AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'enrolments' ), $now, $user_id ), array_map( 'intval', $course_ids ) ) );
	}

	private static function rooster_sold_grants( int $user_id ): array {
		$out = array();
		foreach ( Db::col( 'SELECT s.grant_ids FROM %i s WHERE s.user_id = %d AND s.state = %d AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.object_type = %d AND m.object_id = s.id ) LOCK IN SHARE MODE', Db::table( 'sales' ), $user_id, \RoosterLMS\Commerce\SaleState::GRANTED->value, Db::table( 'import_map' ), \RoosterLMS\Import\ImportObject::SALE->value ) as $json ) {
			$ids = json_decode( (string) $json, true );
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				$out[ (int) $id ] = true;
			}
		}
		return $out;
	}

	private function expire_one( int $user_id, int $course_id ): bool {
		$actor = Actor::job();
		return (bool) Transaction::run(
			function () use ( $user_id, $course_id, $actor ): bool {
				Services::people()->lock( $user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $course_id );
				if ( null === $row ) {
					return false;
				}
				$enrolment = Enrolment::from_row( $row );
				$now       = Transaction::now();
				if ( EnrolmentStatus::ACTIVE !== $enrolment->status || null === $enrolment->access_until || $enrolment->access_until > $now ) {
					return false;
				}
				$grants  = Db::rows( 'SELECT id, org_id, sources FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL ORDER BY org_id FOR UPDATE', Db::table( 'grants' ), $user_id, $course_id );
				$sold    = self::rooster_sold_grants( $user_id );
				$targets = array();
				foreach ( $grants as $g ) {
					$sources = (int) $g['sources'];
					if ( 0 === ( $sources & GrantSource::IMPORT->value ) ) {
						continue;
					}
					foreach ( array( GrantSource::IMPORT, GrantSource::PURCHASE, GrantSource::SUBSCRIPTION ) as $bit ) {
						if ( 0 !== ( $sources & $bit->value ) && ( GrantSource::IMPORT === $bit || ! isset( $sold[ (int) $g['id'] ] ) ) ) {
							$targets[] = array( $course_id, (int) $g['org_id'], $bit );
						}
					}
				}
				if ( array() !== $targets ) {
					$this->revoke_set( $user_id, $targets, $actor );
				}
				$status = (int) Db::value( 'SELECT status FROM %i WHERE id = %d FOR UPDATE', Db::table( 'enrolments' ), $enrolment->id );
				if ( EnrolmentStatus::ACTIVE->value === $status && array() !== Db::col( 'SELECT id FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL LOCK IN SHARE MODE', Db::table( 'grants' ), $user_id, $course_id ) ) {
					Db::query( 'UPDATE %i SET access_until = NULL, updated_at = %s WHERE id = %d', Db::table( 'enrolments' ), $now, $enrolment->id );
					$this->forget( $user_id );
					return false;
				}
				if ( EnrolmentStatus::ACTIVE->value === $status ) {
					Db::query( 'UPDATE %i SET status = %d, ended_at = %s, updated_at = %s WHERE id = %d', Db::table( 'enrolments' ), EnrolmentStatus::EXPIRED->value, $now, $now, $enrolment->id );
					( new EventWriter() )->record( new Event( Verb::EXPIRED, $actor, $user_id, $course_id, 0, 0, $enrolment->cycle, null, $enrolment->id ) );
					$this->forget( $user_id );
					$enrolment_id = $enrolment->id;
					Transaction::after_commit(
						static function () use ( $enrolment_id, $user_id, $course_id ): void {
							do_action( 'rooster_lms_enrolment_ended', $enrolment_id, $user_id, $course_id );
						}
					);
					return true;
				}
				return EnrolmentStatus::EXPIRED->value === $status;
			}
		);
	}

	public function grant( int $org_id, int $user_id, int $course_id, GrantSource $source, Actor $actor, bool $archived = false ): GrantResult {
		if ( $org_id < 0 || $course_id <= 0 || null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::check_learner_actor( $org_id, $user_id, $source, $actor );
		self::check_staff_source( $org_id, $source, $actor );
		return Transaction::run(
			function () use ( $org_id, $user_id, $course_id, $source, $actor, $archived ): GrantResult {
			$hooks = array();
				$now   = Transaction::now();
				$repin = false;
				Services::people()->lock( $user_id );
				self::authorize( $org_id, $actor, $user_id );
				if ( $org_id > 0 ) {
					$member = Db::row( 'SELECT roles, left_at FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
					$org = Db::row( 'SELECT status, settings FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
					if ( null === $org || OrgStatus::DELETED->value === (int) $org['status'] ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					if ( OrgStatus::ACTIVE->value !== (int) $org['status'] ) {
						DomainError::raise( ErrorCode::ORG_NOT_ACTIVE );
					}
					if ( null === $member || null !== $member['left_at'] || 0 === ( (int) $member['roles'] & MemberRole::LEARNER->value ) ) {
						DomainError::raise( ErrorCode::NOT_A_MEMBER );
					}
					$repin = OrgSettings::from_json( null === $org['settings'] ? null : (string) $org['settings'] )->multi_org;
					if ( null === Db::row( 'SELECT course_id FROM %i WHERE org_id = %d AND course_id = %d LOCK IN SHARE MODE', Db::table( 'org_catalogue' ), $org_id, $course_id ) ) {
						DomainError::raise( ErrorCode::NOT_IN_CATALOGUE );
					}
				}
				if ( GrantSource::SELF === $source ) {
					Services::capacity()->assert_place_locked( $course_id, $user_id );
				}
				$course = Db::row( 'SELECT state, visibility, enrol_policy, available_from, coming_soon_flags FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'courses' ), $course_id );
				if ( null === $course ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( ObjectState::ACTIVE->value !== (int) $course['state'] && ! ( $archived && ObjectState::ARCHIVED->value === (int) $course['state'] ) ) {
					DomainError::raise( ErrorCode::COURSE_NOT_ACTIVE );
				}
				if ( GrantSource::SELF === $source && ( CourseVisibility::ORG_ONLY->value === (int) $course['visibility'] || EnrolPolicy::OPEN->value !== (int) $course['enrol_policy'] ) ) {
					DomainError::raise( ErrorCode::NOT_OPEN );
				}
				if ( \RoosterLMS\CourseInfo\ComingSoon::grant_closed( $course_id, (int) $course['coming_soon_flags'], null === $course['available_from'] ? null : (string) $course['available_from'], $now, $source, $actor ) ) {
					DomainError::raise( ErrorCode::NOT_OPEN );
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );

				$set    = Db::rows( 'SELECT id, org_id, sources, revoked_at FROM %i WHERE user_id = %d AND course_id = %d ORDER BY id FOR UPDATE', Db::table( 'grants' ), $user_id, $course_id );
				self::clear_import_end( $user_id, array( $course_id ), $source, $actor, $now );
				$target = null;
				foreach ( $set as $row ) {
					if ( (int) $row['org_id'] === $org_id ) {
						$target = $row;
					}
				}
				$bit = $source->value;
				$before = self::active_mask( $set );
				$after  = $before | $bit;

				if ( null === $target ) {
					Db::query( 'INSERT INTO %i (org_id, user_id, course_id, sources, granted_at, granted_by) VALUES (%d, %d, %d, %d, %s, %d)', Db::table( 'grants' ), $org_id, $user_id, $course_id, $bit, $now, $actor->user_id );
					$grant_id = Db::insert_id();
					$sources  = $bit;
					$outcome  = GrantOutcome::CREATED;
				} elseif ( null === $target['revoked_at'] ) {
					$grant_id = (int) $target['id'];
					$sources  = (int) $target['sources'];
					if ( ( $sources & $bit ) !== 0 ) {
						$row = Db::row( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d LOCK IN SHARE MODE', Db::table( 'enrolments' ), $user_id, $course_id );
						return new GrantResult( GrantOutcome::UNCHANGED, $grant_id, $sources, null === $row ? null : Enrolment::from_row( $row ), false );
					}
					$sources |= $bit;
					Db::query( 'UPDATE %i SET sources = %d WHERE id = %d', Db::table( 'grants' ), $sources, $grant_id );
					$outcome = GrantOutcome::SOURCE_ADDED;
				} else {
					$grant_id = (int) $target['id'];
					$sources  = $bit;
					Db::query( 'UPDATE %i SET sources = %d, revoked_at = NULL, revoked_by = NULL, granted_at = %s, granted_by = %d WHERE id = %d', Db::table( 'grants' ), $bit, $now, $actor->user_id, $grant_id );
					$outcome = GrantOutcome::REACTIVATED;
				}

				$events   = array();
				$events[] = GrantOutcome::SOURCE_ADDED === $outcome
					? new Event( Verb::GRANT_SOURCE_ADDED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bit, $grant_id )
					: new Event( Verb::GRANTED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bit, $grant_id );

				$enrolment_changed = false;
				if ( GrantOutcome::SOURCE_ADDED === $outcome ) {
					$row       = Db::row( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d LOCK IN SHARE MODE', Db::table( 'enrolments' ), $user_id, $course_id );
					$enrolment = null === $row ? null : Enrolment::from_row( $row );
					if ( self::promoted( $before, $after, $enrolment ) ) {
						$status = (int) Db::value( 'SELECT status FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $course_id, $enrolment->cycle );
						( new Stats() )->course( $course_id, 1, 1 === $status ? 1 : 0, 2 === $status ? 1 : 0 );
					}
				} else {
					$row       = Db::row( 'SELECT * FROM %i WHERE user_id = %d AND course_id = %d FOR UPDATE', Db::table( 'enrolments' ), $user_id, $course_id );
					$was       = null === $row ? null : Enrolment::from_row( $row );
					$was_staff = self::promoted( $before, $after, $was );
					if ( null === $row ) {
						Db::query( 'INSERT INTO %i (user_id, course_id, status, cycle, enrolled_at, updated_at) VALUES (%d, %d, %d, 1, %s, %s)', Db::table( 'enrolments' ), $user_id, $course_id, EnrolmentStatus::ACTIVE->value, $now, $now );
						$enrolment         = new Enrolment( Db::insert_id(), $user_id, $course_id, EnrolmentStatus::ACTIVE, 1, $now, null, null );
						$enrolment_changed = true;
					} else {
						$enrolment = Enrolment::from_row( $row );
						if ( EnrolmentStatus::ACTIVE !== $enrolment->status ) {
							$until = null !== $enrolment->access_until && $enrolment->access_until > $now ? $enrolment->access_until : null;
							Db::query( 'UPDATE %i SET status = %d, ended_at = NULL, access_until = IF(access_until <= %s, NULL, access_until), updated_at = %s WHERE id = %d', Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value, $now, $now, $enrolment->id );
							$enrolment         = new Enrolment( $enrolment->id, $user_id, $course_id, EnrolmentStatus::ACTIVE, $enrolment->cycle, $enrolment->enrolled_at, $until, null );
							$enrolment_changed = true;
						}
					}
					if ( $enrolment_changed ) {
						$events[] = new Event( Verb::ENROLLED, $actor, $user_id, $course_id, 0, $org_id, $enrolment->cycle, (float) $bit, $enrolment->id );
					}
					$progress = Db::row( 'SELECT status FROM %i WHERE user_id = %d AND course_id = %d AND cycle = %d FOR UPDATE', Db::table( 'progress' ), $user_id, $course_id, $enrolment->cycle );
					if ( null === $progress ) {
						$total = \RoosterLMS\Progress\ProgressService::required_totals( $user_id, array( $course_id ), array( $course_id => $org_id ) )[ $course_id ] ?? 0;
						Db::query( 'INSERT INTO %i (user_id, course_id, cycle, status, items_total, updated_at, steer_org_id) VALUES (%d, %d, %d, 0, %d, %s, %d)', Db::table( 'progress' ), $user_id, $course_id, $enrolment->cycle, $total, $now, $org_id );
						$status = 0;
					} elseif ( $enrolment_changed ) {
						if ( $repin && null !== $row && ProgressStatus::COMPLETED->value !== (int) $progress['status'] ) {
							Db::query( 'UPDATE %i SET steer_org_id = %d WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $org_id, $user_id, $course_id, $enrolment->cycle );
							Services::programme_gate()->forget( $user_id );
						}
						$status = Services::progress()->refresh_locked( $user_id, $course_id, $enrolment->cycle, $actor )->status->value;
					} else {
						$status = (int) $progress['status'];
					}
					$stats = new Stats();
					if ( ( $enrolment_changed && GrantSource::counts( $after ) ) || ( ! $enrolment_changed && $was_staff ) ) {
						$stats->course( $course_id, 1, 1 === $status ? 1 : 0, 2 === $status ? 1 : 0 );
					}
					if ( $org_id > 0 ) {
						$b = Stats::bucket( $status, 1 );
						$stats->org( array( $org_id ), $course_id, 1, $b[0], $b[1], $b[2], $user_id );
					}
				}
				( new EventWriter() )->record( ...$events );
				$this->forget( $user_id );

				$enrolment_id = null === $enrolment ? 0 : $enrolment->id;
				$hooks[]      = static function () use ( $grant_id, $org_id, $user_id, $course_id, $outcome, $actor ): void {
					self::grant_changed( $grant_id, $org_id, $user_id, $course_id, $outcome, $actor );
				};
				if ( $enrolment_changed ) {
					$hooks[] = static function () use ( $enrolment_id, $user_id, $course_id, $org_id, $bit ): void {
						self::enrolled( $enrolment_id, $user_id, $course_id, $org_id, $bit );
					};
				}
				foreach ( $hooks as $hook ) {
					Transaction::after_commit( $hook );
				}
				return new GrantResult( $outcome, $grant_id, $sources, $enrolment, $enrolment_changed, $bit );
			}
		);
	}

	public function revoke( int $org_id, int $user_id, int $course_id, ?GrantSource $source, Actor $actor ): GrantResult {
		if ( $actor->is_learner() && ( null === $source || GrantSource::SELF !== $source ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		self::check_learner_actor( $org_id, $user_id, $source ?? GrantSource::SELF, $actor );
		return Transaction::run(
			function () use ( $org_id, $user_id, $course_id, $source, $actor ): GrantResult {
			Services::people()->lock( $user_id );
				self::authorize( $org_id, $actor, $user_id );
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				$set     = Db::rows( 'SELECT id, org_id, course_id, sources, revoked_at, cohort_id FROM %i WHERE user_id = %d AND course_id = %d ORDER BY id FOR UPDATE', Db::table( 'grants' ), $user_id, $course_id );
				$batch   = ( new Stats() )->deferred();
				$results = $this->apply_revokes( $user_id, array( $course_id => $set ), array( array( $course_id, $org_id, $source ) ), $actor, $batch );
				$batch->apply();
				return $results[ $course_id . ':' . $org_id ];
			}
		);
	}

	public function revoke_all_in_org( int $org_id, int $user_id, Actor $actor ): int {
		return (int) Transaction::run(
			function () use ( $org_id, $user_id, $actor ): int {
			Services::people()->lock( $user_id );
				self::authorize( $org_id, $actor, $user_id );
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				$rows    = Db::rows( 'SELECT id, course_id FROM %i WHERE org_id = %d AND user_id = %d AND revoked_at IS NULL ORDER BY course_id FOR UPDATE', Db::table( 'grants' ), $org_id, $user_id );
				$targets = array();
				foreach ( $rows as $row ) {
					$targets[] = array( (int) $row['course_id'], $org_id, null );
				}
				return $this->revoke_targets( $user_id, $targets, $actor );
			}
		);
	}

	public function revoke_all_for_user( int $user_id, Actor $actor ): int {
		return (int) Transaction::run(
			function () use ( $user_id, $actor ): int {
			Services::people()->lock( $user_id );
				Authorize::site_admin( $actor );
				$rows    = Db::rows( 'SELECT id, org_id, course_id FROM %i WHERE user_id = %d AND revoked_at IS NULL ORDER BY course_id, org_id FOR UPDATE', Db::table( 'grants' ), $user_id );
				$targets = array();
				foreach ( $rows as $row ) {
					$targets[] = array( (int) $row['course_id'], (int) $row['org_id'], null );
				}
				return $this->revoke_targets( $user_id, $targets, $actor );
			}
		);
	}

	public function grant_many( int $org_id, int $user_id, array $course_ids, GrantSource $source, Actor $actor, ?GrantTerms $terms = null, bool $archived = false ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		sort( $course_ids );
		if ( $org_id < 0 || null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::check_learner_actor( $org_id, $user_id, $source, $actor );
		if ( GrantSource::STAFF === $source ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( array() === $course_ids ) {
			return array();
		}
		$terms  = null === $terms || $terms->is_empty() ? null : $terms;
		$cohort = null === $terms ? null : self::terms_cohort( $org_id, $course_ids, $terms );
		return Transaction::run(
			function () use ( $org_id, $user_id, $course_ids, $source, $actor, $terms, $cohort ): array {
			$now   = Transaction::now();
				$repin = false;
				Services::people()->lock( $user_id );
				self::authorize( $org_id, $actor, $user_id );
				$catalogue = array();
				if ( $org_id > 0 ) {
					$member = Db::row( 'SELECT roles, left_at FROM %i WHERE org_id = %d AND user_id = %d FOR UPDATE', Db::table( 'org_members' ), $org_id, $user_id );
					$org = Db::row( 'SELECT status, settings FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
					if ( null === $org || OrgStatus::DELETED->value === (int) $org['status'] ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					if ( OrgStatus::ACTIVE->value !== (int) $org['status'] ) {
						DomainError::raise( ErrorCode::ORG_NOT_ACTIVE );
					}
					if ( null === $member || null !== $member['left_at'] || 0 === ( (int) $member['roles'] & MemberRole::LEARNER->value ) ) {
						DomainError::raise( ErrorCode::NOT_A_MEMBER );
					}
					$repin     = OrgSettings::from_json( null === $org['settings'] ? null : (string) $org['settings'] )->multi_org;
					$catalogue = array_flip( array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE org_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id LOCK IN SHARE MODE', array_merge( array( Db::table( 'org_catalogue' ), $org_id ), $course_ids ) ) ) );
				}
				$ok = array();
				foreach ( Db::rows( 'SELECT id, state, visibility, enrol_policy, available_from, coming_soon_flags FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY id LOCK IN SHARE MODE', array_merge( array( Db::table( 'courses' ) ), $course_ids ) ) as $course ) {
					$id = (int) $course['id'];
					$live = ObjectState::ACTIVE->value === (int) $course['state'] || ( $archived && ObjectState::ARCHIVED->value === (int) $course['state'] );
					if ( ! $live || ( $org_id > 0 && ! isset( $catalogue[ $id ] ) ) ) {
						continue;
					}
					if ( GrantSource::SELF === $source && ( CourseVisibility::ORG_ONLY->value === (int) $course['visibility'] || EnrolPolicy::OPEN->value !== (int) $course['enrol_policy'] ) ) {
						continue;
					}
					if ( \RoosterLMS\CourseInfo\ComingSoon::grant_closed( $id, (int) $course['coming_soon_flags'], null === $course['available_from'] ? null : (string) $course['available_from'], $now, $source, $actor ) ) {
						continue;
					}
					$ok[] = $id;
				}
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				if ( array() === $ok ) {
					return array();
				}
				return $this->grant_locked( $org_id, $user_id, $ok, $source->value, $actor, $now, $terms, $cohort, $repin );
			}
		);
	}

	public function revoke_placement_for_offering( int $offering_id, int $user_id, Actor $actor ): bool {
		Services::offering_repo()->forget();
		$offering = Services::offering_repo()->get( $offering_id );
		if ( null === $offering ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return (bool) Transaction::run(
			function () use ( $offering, $user_id, $actor ): bool {
				Services::people()->lock( $user_id );
				$results   = $this->revoke_many( $offering->org_id, $user_id, array( $offering->course_id ), GrantSource::PLACEMENT, $actor );
				$withdrawn = Services::offerings()->withdraw( $offering->id, $user_id, $actor );
				$revoked   = isset( $results[ $offering->course_id ] ) && $results[ $offering->course_id ]->changed();
				return $revoked || $withdrawn;
			}
		);
	}

	private static function terms_cohort( int $org_id, array $course_ids, GrantTerms $terms ): ?Cohort {
		if ( $terms->cohort_id <= 0 ) {
			return null;
		}
		Services::cohort_repo()->forget();
		$cohort = Services::cohort_repo()->get( $terms->cohort_id );
		if ( null === $cohort || $org_id <= 0 || $cohort->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $cohort->is_active() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
		}
		if ( ! $cohort->is_programme() ) {
			foreach ( $course_ids as $course_id ) {
				if ( (int) $course_id !== $cohort->course_id ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'cohort_course' ) );
				}
			}
		}
		return $cohort;
	}

	private static function terms_set( ?GrantTerms $terms, bool $all ): SqlPart {
		if ( null === $terms ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$set = SqlPart::of( '' );
		if ( $terms->cohort_id > 0 ) {
			$set = $set->add( SqlPart::of( ', cohort_id = %d', $terms->cohort_id ) );
		}
		if ( null !== $terms->due_at ) {
			$set = $set->add( SqlPart::of( ', due_at = %s', $terms->due_at ) );
		}
		if ( $all && null !== $terms->expires_at ) {
			$set = $set->add( SqlPart::of( ', expires_at = %s', $terms->expires_at ) );
		}
		return $set;
	}

	public function revoke_many( int $org_id, int $user_id, array $course_ids, ?GrantSource $source, Actor $actor ): array {
		if ( $actor->is_learner() && ( null === $source || GrantSource::SELF !== $source ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		self::check_learner_actor( $org_id, $user_id, $source ?? GrantSource::SELF, $actor );
		$course_ids = CourseRepository::ids( $course_ids );
		sort( $course_ids );
		if ( array() === $course_ids ) {
			return array();
		}
		return Transaction::run(
			function () use ( $org_id, $user_id, $course_ids, $source, $actor ): array {
				Services::people()->lock( $user_id );
				self::authorize( $org_id, $actor, $user_id );
				ProtectedAccounts::assert_manageable( $user_id, $actor );
				$targets = array();
				foreach ( $course_ids as $course_id ) {
					$targets[] = array( $course_id, $org_id, $source );
				}
				$out = array();
				foreach ( $this->revoke_set( $user_id, $targets, $actor ) as $key => $result ) {
					$out[ (int) strtok( (string) $key, ':' ) ] = $result;
				}
				ksort( $out );
				return $out;
			}
		);
	}

	public function import_grants( int $org_id, int $user_id, array $grants, Actor $actor ): array {
		if ( ! $actor->is_import() ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$by_course = array();
		foreach ( $grants as $grant ) {
			if ( $grant instanceof ImportedGrant && $grant->course_id > 0 ) {
				$by_course[ $grant->course_id ] = $grant;
			}
		}
		ksort( $by_course );
		if ( $org_id < 0 || $user_id <= 0 || array() === $by_course ) {
			return array();
		}
		return Transaction::run(
			function () use ( $org_id, $user_id, $by_course, $actor ): array {
			$now     = Transaction::now();
				$courses = array_keys( $by_course );
				Services::people()->lock( $user_id );
				$targets = array();
				$before  = array();
				foreach ( Db::rows( 'SELECT id, org_id, course_id, sources, granted_at, revoked_at FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY course_id, id FOR UPDATE', array_merge( array( Db::table( 'grants' ), $user_id ), $courses ) ) as $row ) {
					if ( (int) $row['org_id'] === $org_id ) {
						$targets[ (int) $row['course_id'] ] = $row;
					}
					$before[ (int) $row['course_id'] ] = ( $before[ (int) $row['course_id'] ] ?? 0 ) | self::active_mask( array( $row ) );
				}
				$enrolments = array();
				foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY course_id FOR UPDATE', array_merge( array( Db::table( 'enrolments' ), $user_id ), $courses ) ) as $row ) {
					$enrolments[ (int) $row['course_id'] ] = Enrolment::from_row( $row );
				}
				$events  = array();
				$results = array();
				$active  = array();
				foreach ( $by_course as $course_id => $grant ) {
					$bits    = ( $grant->sources & 0xFFFF & ~GrantSource::STAFF->value ) > 0 ? ( $grant->sources & 0xFFFF & ~GrantSource::STAFF->value ) : GrantSource::IMPORT->value;
					$revoked = null !== $grant->revoked_at && '' !== $grant->revoked_at ? $grant->revoked_at : null;
					$target  = $targets[ $course_id ] ?? null;
					if ( null === $target ) {
						if ( null === $revoked ) {
							Db::query( 'INSERT INTO %i (org_id, user_id, course_id, sources, granted_at, granted_by) VALUES (%d, %d, %d, %d, %s, 0)', Db::table( 'grants' ), $org_id, $user_id, $course_id, $bits, $grant->granted_at );
						} else {
							Db::query( 'INSERT INTO %i (org_id, user_id, course_id, sources, granted_at, granted_by, revoked_at, revoked_by) VALUES (%d, %d, %d, 0, %s, 0, %s, 0)', Db::table( 'grants' ), $org_id, $user_id, $course_id, $grant->granted_at, $revoked );
						}
						$grant_id = Db::insert_id();
						$events[] = new Event( Verb::GRANTED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bits, $actor->ref_id, $grant->granted_at );
						if ( null !== $revoked ) {
							$events[] = new Event( Verb::REVOKED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bits, $actor->ref_id, $revoked );
							$ended = false;
							if ( ! isset( $enrolments[ $course_id ] ) && 0 === ( $before[ $course_id ] ?? 0 ) ) {
								$enrolments[ $course_id ] = $this->insert_ended( $org_id, $user_id, $course_id, $grant->granted_at, max( $grant->granted_at, $revoked ), $now );
								$events[]                 = new Event( Verb::ENROLLED, $actor, $user_id, $course_id, 0, $org_id, 1, (float) $bits, $actor->ref_id, $grant->granted_at );
								$events[]                 = new Event( Verb::ENDED, $actor, $user_id, $course_id, 0, $org_id, 1, null, $enrolments[ $course_id ]->id, max( $grant->granted_at, $revoked ) );
								$ended                    = true;
							}
							$results[ $course_id ] = new GrantResult( GrantOutcome::CREATED, $grant_id, 0, $enrolments[ $course_id ] ?? null, $ended );
							continue;
						}
						$results[ $course_id ] = new GrantResult( GrantOutcome::CREATED, $grant_id, $bits, null, false, $bits );
						$active[ $course_id ]  = $grant_id;
						continue;
					}
					$grant_id = (int) $target['id'];
					$was      = null === $target['revoked_at'];
					$earliest = min( (string) $target['granted_at'], $grant->granted_at );
					if ( null !== $revoked || ( $was && ( (int) $target['sources'] & $bits ) === $bits && $earliest === (string) $target['granted_at'] ) ) {
						$results[ $course_id ] = new GrantResult( GrantOutcome::UNCHANGED, $grant_id, $was ? (int) $target['sources'] : 0, $enrolments[ $course_id ] ?? null, false );
						continue;
					}
					$sources = $was ? ( (int) $target['sources'] | $bits ) : $bits;
					Db::query( 'UPDATE %i SET sources = %d, granted_at = %s, revoked_at = NULL, revoked_by = NULL WHERE id = %d', Db::table( 'grants' ), $sources, $earliest, $grant_id );
					$events[]              = new Event( $was ? Verb::GRANT_SOURCE_ADDED : Verb::GRANTED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bits, $actor->ref_id, $grant->granted_at );
					$results[ $course_id ] = new GrantResult( $was ? GrantOutcome::SOURCE_ADDED : GrantOutcome::REACTIVATED, $grant_id, $sources, $enrolments[ $course_id ] ?? null, false, $was ? ( $bits & ~( (int) $target['sources'] ) ) : $bits );
					if ( ! $was ) {
						$active[ $course_id ] = $grant_id;
					}
				}
				$batch    = ( new Stats() )->deferred();
				$promoted = array();
				foreach ( $results as $course_id => $result ) {
					if ( GrantOutcome::SOURCE_ADDED === $result->outcome && self::promoted( $before[ $course_id ] ?? 0, ( $before[ $course_id ] ?? 0 ) | $result->sources, $enrolments[ $course_id ] ?? null ) ) {
						$promoted[] = $course_id;
					}
				}
				$this->count_promoted( $user_id, $promoted, $enrolments, $batch );
				if ( array() !== $active ) {
					$this->activate_locked( $org_id, $user_id, $active, $by_course, $enrolments, $results, $events, $batch, $actor, $now, 0, $before );
				}
				foreach ( $by_course as $course_id => $grant ) {
					$enrolment = $enrolments[ $course_id ] ?? null;
					if ( null !== $enrolment && ! isset( $active[ $course_id ] ) && null === $grant->revoked_at && $grant->granted_at < $enrolment->enrolled_at ) {
						Db::query( 'UPDATE %i SET enrolled_at = %s WHERE id = %d', Db::table( 'enrolments' ), $grant->granted_at, $enrolment->id );
					}
				}
				$batch->apply();
				( new EventWriter() )->record( ...$events );
				$this->forget( $user_id );
				return $results;
			}
		);
	}

	private function insert_ended( int $org_id, int $user_id, int $course_id, string $enrolled_at, string $ended_at, string $now ): Enrolment {
		Db::query( 'INSERT INTO %i (user_id, course_id, status, cycle, enrolled_at, ended_at, updated_at) VALUES (%d, %d, %d, 1, %s, %s, %s)', Db::table( 'enrolments' ), $user_id, $course_id, EnrolmentStatus::ENDED->value, $enrolled_at, $ended_at, $now );
		$id    = Db::insert_id();
		$total = \RoosterLMS\Progress\ProgressService::required_totals( $user_id, array( $course_id ), array( $course_id => $org_id ) )[ $course_id ] ?? 0;
		Db::query( 'INSERT INTO %i (user_id, course_id, cycle, status, items_total, updated_at, steer_org_id) VALUES (%d, %d, 1, 0, %d, %s, %d) ON DUPLICATE KEY UPDATE updated_at = updated_at', Db::table( 'progress' ), $user_id, $course_id, $total, $now, $org_id );
		return new Enrolment( $id, $user_id, $course_id, EnrolmentStatus::ENDED, 1, $enrolled_at, null, $ended_at );
	}

	private function grant_locked( int $org_id, int $user_id, array $course_ids, int $bit, Actor $actor, string $now, ?GrantTerms $terms = null, ?Cohort $cohort = null, bool $repin = false ): array {
		global $wpdb;
		$targets = array();
		$before  = array();
		foreach ( Db::rows( 'SELECT id, org_id, course_id, sources, revoked_at, cohort_id, due_at FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id, id FOR UPDATE', array_merge( array( Db::table( 'grants' ), $user_id ), $course_ids ) ) as $row ) {
			if ( (int) $row['org_id'] === $org_id ) {
				$targets[ (int) $row['course_id'] ] = $row;
			}
			$before[ (int) $row['course_id'] ] = ( $before[ (int) $row['course_id'] ] ?? 0 ) | self::active_mask( array( $row ) );
		}
		self::clear_import_end( $user_id, $course_ids, $bit, $actor, $now );
		if ( null !== $cohort ) {
			$state = Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'cohorts' ), $cohort->id );
			if ( null === $state ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( Cohort::ACTIVE !== (int) $state ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
			}
		}
		$enrolments = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id FOR UPDATE', array_merge( array( Db::table( 'enrolments' ), $user_id ), $course_ids ) ) as $row ) {
			$enrolments[ (int) $row['course_id'] ] = Enrolment::from_row( $row );
		}
		$results    = array();
		$events     = array();
		$create     = array();
		$add_bit    = array();
		$terms_only = array();
		$reactivate = array();
		$active     = array();
		$promoted   = array();
		$cohort_moves = array();
		$new_cohort   = null === $terms ? 0 : $terms->cohort_id;
		foreach ( $course_ids as $course_id ) {
			$target = $targets[ $course_id ] ?? null;
			if ( null === $target ) {
				$create[] = $course_id;
				continue;
			}
			$grant_id = (int) $target['id'];
			if ( $new_cohort > 0 && ( null !== $target['revoked_at'] || (int) $target['cohort_id'] !== $new_cohort ) ) {
				$cohort_moves[ $grant_id ] = array( $course_id, null === $target['revoked_at'] ? (int) $target['cohort_id'] : 0 );
			}
			if ( null === $target['revoked_at'] ) {
				$sources = (int) $target['sources'];
				if ( ( $sources & $bit ) !== 0 ) {
					$results[ $course_id ] = new GrantResult( GrantOutcome::UNCHANGED, $grant_id, $sources, $enrolments[ $course_id ] ?? null, false );
					if ( null !== $terms && ( isset( $cohort_moves[ $grant_id ] ) || ( null !== $terms->due_at && (string) $target['due_at'] !== $terms->due_at ) ) ) {
						$terms_only[] = $grant_id;
					}
					continue;
				}
				$add_bit[] = $grant_id;
				if ( self::promoted( $before[ $course_id ] ?? 0, ( $before[ $course_id ] ?? 0 ) | $bit, $enrolments[ $course_id ] ?? null ) ) {
					$promoted[] = $course_id;
				}
				$events[]              = new Event( Verb::GRANT_SOURCE_ADDED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bit, $grant_id );
				$results[ $course_id ] = new GrantResult( GrantOutcome::SOURCE_ADDED, $grant_id, $sources | $bit, $enrolments[ $course_id ] ?? null, false, $bit );
				continue;
			}
			$reactivate[]          = $grant_id;
			$active[ $course_id ]  = $grant_id;
			$events[]              = new Event( Verb::GRANTED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bit, $grant_id );
			$results[ $course_id ] = new GrantResult( GrantOutcome::REACTIVATED, $grant_id, $bit, null, false, $bit );
		}
		$update = array_merge( $add_bit, $terms_only );
		if ( array() !== $update ) {
			Db::query( SqlPart::of( 'UPDATE %i SET sources = sources | %d', Db::table( 'grants' ), $bit )->add( self::terms_set( $terms, false ) )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $update ), '%d' ) ) . ')', $update ) ) );
		}
		if ( array() !== $reactivate ) {
			Db::query( SqlPart::of( 'UPDATE %i SET sources = %d, revoked_at = NULL, revoked_by = NULL, granted_at = %s, granted_by = %d', Db::table( 'grants' ), $bit, $now, $actor->user_id )->add( self::terms_set( $terms, true ) )->add( SqlPart::of( ' WHERE id IN (' . implode( ',', array_fill( 0, count( $reactivate ), '%d' ) ) . ')', $reactivate ) ) );
		}
		if ( array() !== $create ) {
			$values = array();
			foreach ( $create as $course_id ) {
				$values[] = null === $terms
					? SqlPart::of( '(%d, %d, %d, %d, %s, %d)', $org_id, $user_id, $course_id, $bit, $now, $actor->user_id )
					: SqlPart::of( '(%d, %d, %d, %d, %s, %d, %d, ', $org_id, $user_id, $course_id, $bit, $now, $actor->user_id, $terms->cohort_id )->add( null === $terms->due_at ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $terms->due_at ) )->add( ', ' )->add( null === $terms->expires_at ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $terms->expires_at ) )->add( ')' );
			}
			$columns = null === $terms ? '(org_id, user_id, course_id, sources, granted_at, granted_by)' : '(org_id, user_id, course_id, sources, granted_at, granted_by, cohort_id, due_at, expires_at)';
			Db::query( SqlPart::of( 'INSERT INTO %i ', Db::table( 'grants' ) )->add( $columns . ' VALUES ' )->add( SqlPart::join( ', ', $values ) ) );
			$ids = Db::rows( 'SELECT id, course_id FROM %i WHERE org_id = %d AND user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $create ), '%d' ) ) . ') ORDER BY course_id FOR UPDATE', array_merge( array( Db::table( 'grants' ), $org_id, $user_id ), $create ) );
			foreach ( $ids as $row ) {
				$course_id             = (int) $row['course_id'];
				$grant_id              = (int) $row['id'];
				$active[ $course_id ]  = $grant_id;
				$events[]              = new Event( Verb::GRANTED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $bit, $grant_id );
				$results[ $course_id ] = new GrantResult( GrantOutcome::CREATED, $grant_id, $bit, null, false, $bit );
				if ( $new_cohort > 0 ) {
					$cohort_moves[ $grant_id ] = array( $course_id, 0 );
				}
			}
		}
		if ( array() !== $cohort_moves ) {
			$left = array();
			foreach ( $cohort_moves as $move ) {
				$events[] = new Event( Verb::COHORT_CHANGED, $actor, $user_id, $move[0], 0, $org_id, 0, 1.0, $new_cohort );
				if ( $move[1] > 0 ) {
					$left[ $move[1] ] = true;
				}
			}
			if ( null !== $cohort && ! $cohort->is_programme() ) {
				\RoosterLMS\Orgs\CohortService::membership_changed( $new_cohort, array( $user_id ), true );
				foreach ( array_keys( $left ) as $old_cohort ) {
					\RoosterLMS\Orgs\CohortService::membership_changed( (int) $old_cohort, array( $user_id ), false );
				}
			}
			Services::cohort_repo()->forget();
			Services::policy_resolver()->forget();
		}
		ksort( $active );
		$batch = ( new Stats() )->deferred();
		$this->count_promoted( $user_id, $promoted, $enrolments, $batch );
		$this->activate_locked( $org_id, $user_id, $active, array(), $enrolments, $results, $events, $batch, $actor, $now, $bit, $before, $repin );
		$batch->apply();
		usort( $events, static fn( Event $a, Event $b ): int => array( $a->course_id, $a->verb->value ) <=> array( $b->course_id, $b->verb->value ) );
		( new EventWriter() )->record( ...$events );
		$this->forget( $user_id );
		ksort( $results );
		foreach ( $results as $course_id => $result ) {
			if ( ! $result->changed() ) {
				continue;
			}
			$grant_id = $result->grant_id;
			$outcome  = $result->outcome;
			Transaction::after_commit(
				static function () use ( $grant_id, $org_id, $user_id, $course_id, $outcome, $actor ): void {
					self::grant_changed( $grant_id, $org_id, $user_id, (int) $course_id, $outcome, $actor );
				}
			);
			if ( $result->enrolment_changed && null !== $result->enrolment ) {
				$enrolment_id = $result->enrolment->id;
				Transaction::after_commit(
					static function () use ( $enrolment_id, $user_id, $course_id, $org_id, $bit ): void {
						self::enrolled( $enrolment_id, $user_id, (int) $course_id, $org_id, $bit );
					}
				);
			}
		}
		return $results;
	}

	private function activate_locked( int $org_id, int $user_id, array $active, array $imported, array &$enrolments, array &$results, array &$events, StatsBatch $batch, Actor $actor, string $now, int $bit = 0, array $before = array(), bool $repin = false ): void {
		global $wpdb;
		if ( array() === $active ) {
			return;
		}
		$courses = array_keys( $active );
		$changed = array();
		$insert  = array();
		$revive  = array();
		$after   = array();
		$staff   = array();
		foreach ( $courses as $course_id ) {
			$enrolment           = $enrolments[ $course_id ] ?? null;
			$after[ $course_id ] = ( $before[ $course_id ] ?? 0 ) | ( isset( $imported[ $course_id ] ) ? (int) ( $results[ $course_id ]->sources ?? 0 ) : $bit );
			$staff[ $course_id ] = self::promoted( $before[ $course_id ] ?? 0, $after[ $course_id ], $enrolment );
			if ( null === $enrolment ) {
				$insert[] = $course_id;
			} elseif ( EnrolmentStatus::ACTIVE !== $enrolment->status ) {
				$revive[]              = $enrolment->id;
				$changed[ $course_id ] = true;
			}
		}
		if ( array() !== $insert ) {
			$values = array();
			foreach ( $insert as $course_id ) {
				$at       = isset( $imported[ $course_id ] ) ? $imported[ $course_id ]->granted_at : $now;
				$values[] = SqlPart::of( '(%d, %d, %d, 1, %s, %s)', $user_id, $course_id, EnrolmentStatus::ACTIVE->value, $at, $now );
			}
			Db::query( SqlPart::of( 'INSERT INTO %i (user_id, course_id, status, cycle, enrolled_at, updated_at) VALUES ', Db::table( 'enrolments' ) )->add( SqlPart::join( ', ', $values ) ) );
			foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $insert ), '%d' ) ) . ') ORDER BY course_id FOR UPDATE', array_merge( array( Db::table( 'enrolments' ), $user_id ), $insert ) ) as $row ) {
				$enrolments[ (int) $row['course_id'] ] = Enrolment::from_row( $row );
				$changed[ (int) $row['course_id'] ]    = true;
			}
		}
		if ( array() !== $revive ) {
			Db::query( 'UPDATE %i SET status = %d, ended_at = NULL, access_until = IF(access_until <= %s, NULL, access_until), updated_at = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $revive ), '%d' ) ) . ')', array_merge( array( Db::table( 'enrolments' ), EnrolmentStatus::ACTIVE->value, $now, $now ), $revive ) );
			foreach ( $courses as $course_id ) {
				$e = $enrolments[ $course_id ] ?? null;
				if ( null !== $e && in_array( $e->id, $revive, true ) ) {
					$enrolments[ $course_id ] = new Enrolment( $e->id, $user_id, $course_id, EnrolmentStatus::ACTIVE, $e->cycle, $e->enrolled_at, null !== $e->access_until && $e->access_until > $now ? $e->access_until : null, null );
				}
			}
		}
		$have = array();
		foreach ( Db::rows( 'SELECT course_id, cycle, status FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'progress' ), $user_id ), $courses ) ) as $row ) {
			$have[ (int) $row['course_id'] . ':' . (int) $row['cycle'] ] = (int) $row['status'];
		}
		$missing = array();
		foreach ( $courses as $course_id ) {
			$cycle = $enrolments[ $course_id ]->cycle;
			if ( ! isset( $have[ $course_id . ':' . $cycle ] ) ) {
				$missing[] = $course_id;
			}
		}
		if ( array() !== $missing ) {
			$totals = \RoosterLMS\Progress\ProgressService::required_totals( $user_id, $missing, array_fill_keys( $missing, $org_id ) );
			$values = array();
			foreach ( $missing as $course_id ) {
				$values[] = SqlPart::of( '(%d, %d, %d, 0, %d, %s, %d)', $user_id, $course_id, $enrolments[ $course_id ]->cycle, $totals[ $course_id ] ?? 0, $now, $org_id );
				$have[ $course_id . ':' . $enrolments[ $course_id ]->cycle ] = 0;
			}
			Db::query( SqlPart::of( 'INSERT INTO %i (user_id, course_id, cycle, status, items_total, updated_at, steer_org_id) VALUES ', Db::table( 'progress' ) )->add( SqlPart::join( ', ', $values ) ) );
		}
		if ( $repin && $org_id > 0 && array() !== $revive ) {
			foreach ( $courses as $course_id ) {
				$e = $enrolments[ $course_id ];
				if ( in_array( $e->id, $revive, true ) && ! in_array( $course_id, $missing, true ) && ProgressStatus::COMPLETED->value !== ( $have[ $course_id . ':' . $e->cycle ] ?? 0 ) ) {
					Db::query( 'UPDATE %i SET steer_org_id = %d WHERE user_id = %d AND course_id = %d AND cycle = %d', Db::table( 'progress' ), $org_id, $user_id, $course_id, $e->cycle );
				}
			}
			Services::programme_gate()->forget( $user_id );
		}
		foreach ( $courses as $course_id ) {
			$enrolment = $enrolments[ $course_id ];
			$key       = $course_id . ':' . $enrolment->cycle;
			$status    = $have[ $key ];
			if ( isset( $changed[ $course_id ] ) && ! in_array( $course_id, $missing, true ) && array() === $imported ) {
				$status = Services::progress()->refresh_locked( $user_id, $course_id, $enrolment->cycle, $actor )->status->value;
			}
			if ( isset( $changed[ $course_id ] ) ) {
				$at       = isset( $imported[ $course_id ] ) ? $imported[ $course_id ]->granted_at : null;
				$events[] = new Event( Verb::ENROLLED, $actor, $user_id, $course_id, 0, $org_id, $enrolment->cycle, (float) ( isset( $imported[ $course_id ] ) ? $imported[ $course_id ]->sources : $bit ), isset( $imported[ $course_id ] ) ? $actor->ref_id : $enrolment->id, $at );
			}
			if ( ( isset( $changed[ $course_id ] ) && GrantSource::counts( $after[ $course_id ] ) ) || ( ! isset( $changed[ $course_id ] ) && $staff[ $course_id ] ) ) {
				$batch->course( $course_id, 1, 1 === $status ? 1 : 0, 2 === $status ? 1 : 0 );
			}
			if ( $org_id > 0 ) {
				$b = Stats::bucket( $status, 1 );
				$batch->org( array( $org_id ), $course_id, 1, $b[0], $b[1], $b[2], $user_id );
			}
			$old                   = $results[ $course_id ] ?? null;
			$results[ $course_id ] = new GrantResult(
				null === $old ? GrantOutcome::CREATED : $old->outcome,
				null === $old ? $active[ $course_id ] : $old->grant_id,
				null === $old ? $bit : $old->sources,
				$enrolment,
				isset( $changed[ $course_id ] ),
				null === $old ? $bit : $old->added
			);
		}
	}

	private function revoke_targets( int $user_id, array $targets, Actor $actor ): int {
		return count( array_filter( $this->revoke_set( $user_id, $targets, $actor ), static fn( GrantResult $r ): bool => GrantOutcome::REVOKED === $r->outcome ) );
	}

	private function revoke_set( int $user_id, array $targets, Actor $actor ): array {
		if ( array() === $targets ) {
			return array();
		}
		$courses = array_values( array_unique( array_map( static fn( array $t ): int => $t[0], $targets ) ) );
		sort( $courses );
		$rows = Db::rows(

				'SELECT id, org_id, course_id, sources, revoked_at, cohort_id FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY course_id, id FOR UPDATE',
				array_merge( array( Db::table( 'grants' ), $user_id ), $courses )

		);
		$sets = array_fill_keys( $courses, array() );
		foreach ( $rows as $row ) {
			$sets[ (int) $row['course_id'] ][] = $row;
		}
		$batch   = ( new Stats() )->deferred();
		$results = $this->apply_revokes( $user_id, $sets, $targets, $actor, $batch );
		$batch->apply();
		return $results;
	}

	private function apply_revokes( int $user_id, array $sets, array $targets, Actor $actor, StatsBatch $batch ): array {
		$now      = Transaction::now();
		$events   = array();
		$results  = array();
		$revoked  = array();
		$hooks    = array();
		$before   = array();
		$unscoped = array();
		$intakes = array();
		foreach ( $sets as $course_id => $rows ) {
			$before[ $course_id ] = self::active_mask( $rows );
		}
		usort( $targets, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		self::handover_before_revokes( $user_id, $sets, $targets, $actor );
		foreach ( $targets as $t ) {
			list( $course_id, $org_id, $source ) = $t;
			$key                                 = $course_id . ':' . $org_id;
			$index                               = null;
			foreach ( $sets[ $course_id ] ?? array() as $i => $row ) {
				if ( (int) $row['org_id'] === $org_id ) {
					$index = $i;
				}
			}
			$row = null === $index ? null : $sets[ $course_id ][ $index ];
			if ( null === $row || null !== $row['revoked_at'] || ( null !== $source && 0 === ( (int) $row['sources'] & $source->value ) ) ) {
				$results[ $key ] = new GrantResult( GrantOutcome::UNCHANGED, null === $row ? 0 : (int) $row['id'], null === $row ? 0 : (int) $row['sources'], null, false );
				continue;
			}
			$grant_id = (int) $row['id'];
			$old      = (int) $row['sources'];
			$remove   = null === $source ? $old : ( $old & $source->value );
			$new      = $old & ~$remove;
			if ( 0 !== ( $remove & GrantSource::PURCHASE->value ) ) {
				$unscoped[] = $grant_id;
			}
			if ( 0 !== $new ) {
				Db::query( 'UPDATE %i SET sources = %d WHERE id = %d', Db::table( 'grants' ), $new, $grant_id );
				$sets[ $course_id ][ $index ]['sources'] = $new;
				$events[]                                = new Event( Verb::GRANT_SOURCE_REMOVED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $remove, $grant_id );
				$results[ $key ]                         = new GrantResult( GrantOutcome::SOURCE_REMOVED, $grant_id, $new, null, false );
				$hooks[]                                 = array( $grant_id, $org_id, $course_id, GrantOutcome::SOURCE_REMOVED );
				continue;
			}
			Db::query( 'UPDATE %i SET sources = 0, revoked_at = %s, revoked_by = %d WHERE id = %d', Db::table( 'grants' ), $now, $actor->user_id, $grant_id );
			$sets[ $course_id ][ $index ]['sources']    = 0;
			$sets[ $course_id ][ $index ]['revoked_at'] = $now;
			$events[]                                   = new Event( Verb::REVOKED, $actor, $user_id, $course_id, 0, $org_id, 0, (float) $remove, $grant_id );
			$revoked[ $course_id ][]                    = array( $key, $org_id, $grant_id );
			$hooks[]                                    = array( $grant_id, $org_id, $course_id, GrantOutcome::REVOKED );
			if ( (int) ( $row['cohort_id'] ?? 0 ) > 0 ) {
				$intakes[ (int) $row['cohort_id'] ] = $course_id;
			}
		}
		if ( array() !== $intakes ) {
			foreach ( Services::cohort_repo()->get_many( array_keys( $intakes ) ) as $cohort_id => $cohort ) {
				if ( $cohort->is_programme() ) {
					continue;
				}
				$events[] = new Event( Verb::COHORT_CHANGED, $actor, $user_id, $intakes[ $cohort_id ], 0, $cohort->org_id, 0, 0.0, $cohort_id );
				\RoosterLMS\Orgs\CohortService::membership_changed( $cohort_id, array( $user_id ), false );
			}
			Services::policy_resolver()->forget();
		}
		$ended = array();
		$demoted = array();
		foreach ( $before as $course_id => $mask ) {
			$left = self::active_mask( $sets[ $course_id ] ?? array() );
			if ( 0 !== $left && GrantSource::counts( $mask ) && ! GrantSource::counts( $left ) ) {
				$demoted[ $course_id ] = true;
			}
		}
		if ( array() !== $revoked || array() !== $demoted ) {
			$courses = array_keys( $revoked + $demoted );
			sort( $courses );
			$enrolments = array();
			foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY course_id FOR UPDATE', array_merge( array( Db::table( 'enrolments' ), $user_id ), $courses ) ) as $row ) {
				$enrolments[ (int) $row['course_id'] ] = Enrolment::from_row( $row );
			}
			$statuses = array();
			foreach ( Db::rows( 'SELECT course_id, cycle, status FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'progress' ), $user_id ), $courses ) ) as $row ) {
				$statuses[ (int) $row['course_id'] . ':' . (int) $row['cycle'] ] = (int) $row['status'];
			}
			foreach ( array_keys( $demoted ) as $course_id ) {
				$enrolment = $enrolments[ $course_id ] ?? null;
				if ( null !== $enrolment && EnrolmentStatus::ACTIVE === $enrolment->status ) {
					$status = $statuses[ $course_id . ':' . $enrolment->cycle ] ?? 0;
					$batch->course( $course_id, -1, 1 === $status ? -1 : 0, 2 === $status ? -1 : 0 );
				}
			}
			foreach ( $revoked as $course_id => $list ) {
				$enrolment = $enrolments[ $course_id ] ?? null;
				$status    = null === $enrolment ? 0 : ( $statuses[ $course_id . ':' . $enrolment->cycle ] ?? 0 );
				$b         = Stats::bucket( $status, -1 );
				foreach ( $list as $entry ) {
					$batch->org( array( $entry[1] ), $course_id, -1, $b[0], $b[1], $b[2], $user_id );
				}
				$others = array_filter( $sets[ $course_id ], static fn( array $row ): bool => null === $row['revoked_at'] );
				if ( array() === $others && null !== $enrolment && EnrolmentStatus::ACTIVE === $enrolment->status ) {
					$end = self::$expiring ? EnrolmentStatus::EXPIRED : EnrolmentStatus::ENDED;
					Db::query( 'UPDATE %i SET status = %d, ended_at = %s, updated_at = %s WHERE id = %d', Db::table( 'enrolments' ), $end->value, $now, $now, $enrolment->id );
					$events[] = new Event( self::$expiring ? Verb::EXPIRED : Verb::ENDED, $actor, $user_id, $course_id, 0, $list[0][1], $enrolment->cycle, null, $enrolment->id );
					if ( GrantSource::counts( $before[ $course_id ] ?? 0 ) ) {
						$batch->course( $course_id, -1, 1 === $status ? -1 : 0, 2 === $status ? -1 : 0 );
					}
					$enrolment = new Enrolment( $enrolment->id, $user_id, $course_id, $end, $enrolment->cycle, $enrolment->enrolled_at, $enrolment->access_until, $now );
					$ended[]   = array( $enrolment->id, $course_id );
				}
				foreach ( $list as $entry ) {
					$results[ $entry[0] ] = new GrantResult( GrantOutcome::REVOKED, $entry[2], 0, $enrolment, in_array( array( $enrolment?->id, $course_id ), $ended, true ) );
				}
			}
		}
		( new EventWriter() )->record( ...$events );
		Services::grant_scope()->purchase_removed( $unscoped );
		$this->forget( $user_id );
		foreach ( $hooks as $h ) {
			list( $grant_id, $org_id, $course_id, $outcome ) = $h;
			Transaction::after_commit(
				static function () use ( $grant_id, $org_id, $user_id, $course_id, $outcome, $actor ): void {
					self::grant_changed( $grant_id, $org_id, $user_id, $course_id, $outcome, $actor );
				}
			);
		}
		foreach ( $ended as $e ) {
			list( $enrolment_id, $course_id ) = $e;
			Transaction::after_commit(
				static function () use ( $enrolment_id, $user_id, $course_id ): void {
					do_action( 'rooster_lms_enrolment_ended', $enrolment_id, $user_id, $course_id );
				}
			);
		}
		return $results;
	}

	private static function handover_before_revokes( int $user_id, array $sets, array $targets, Actor $actor ): void {
		if ( $actor->is_learner() ) {
			return;
		}
		$ending = array();
		foreach ( $targets as $t ) {
			list( $course_id, $org_id, $source ) = $t;
			foreach ( $sets[ $course_id ] ?? array() as $row ) {
				if ( (int) $row['org_id'] !== $org_id || null !== $row['revoked_at'] ) {
					continue;
				}
				$old = (int) $row['sources'];
				if ( 0 === ( $old & ~( null === $source ? $old : ( $old & $source->value ) ) ) ) {
					$ending[ $course_id ][ $org_id ] = true;
				}
			}
		}
		$by_org = array();
		foreach ( $ending as $course_id => $orgs ) {
			$others = false;
			$site   = false;
			foreach ( $sets[ $course_id ] as $row ) {
				$org = (int) $row['org_id'];
				if ( null !== $row['revoked_at'] || isset( $orgs[ $org ] ) ) {
					continue;
				}
				$others = $others || $org > 0;
				$site   = $site || 0 === $org;
			}
			foreach ( array_keys( $orgs ) as $org_id ) {
				if ( $others ) {
					$by_org[ $org_id ][] = (int) $course_id;
					continue;
				}
				if ( $org_id > 0 && $site && self::multi_org_for( $actor, (int) $org_id ) ) {
					$by_org[ $org_id ][] = (int) $course_id;
				}
			}
		}
		foreach ( $by_org as $org_id => $course_ids ) {
			Services::steering()->handover_locked( $user_id, (int) $org_id, $actor, $course_ids );
		}
	}

	private static function multi_org_for( Actor $actor, int $org_id ): bool {
		if ( ! $actor->is_trusted() && $actor->user_id > 0 ) {
			return OrgScope::for_user( $actor->user_id )->multi_org( $org_id );
		}
		return (bool) Services::org_repo()->get( $org_id )?->settings->multi_org;
	}

	public function apply_expiry( GrantResult $result, ?string $until ): void {
		if ( $result->grant_id <= 0 ) {
			return;
		}
		Transaction::run(
			function () use ( $result, $until ): void {
			$row = Db::row( 'SELECT user_id, expires_at FROM %i WHERE id = %d FOR UPDATE', Db::table( 'grants' ), $result->grant_id );
				if ( null === $row ) {
					return;
				}
				$fresh = GrantOutcome::CREATED === $result->outcome || GrantOutcome::REACTIVATED === $result->outcome;
				$old   = null === $row['expires_at'] ? null : (string) $row['expires_at'];
				if ( $fresh ) {
					$new = $until;
				} elseif ( null === $old ) {
					return;
				} else {
					$new = null === $until ? null : max( $old, $until );
				}
				if ( $new === $old ) {
					return;
				}
				if ( null === $new ) {
					Db::query( 'UPDATE %i SET expires_at = NULL WHERE id = %d', Db::table( 'grants' ), $result->grant_id );
				} else {
					Db::query( 'UPDATE %i SET expires_at = %s WHERE id = %d', Db::table( 'grants' ), $new, $result->grant_id );
				}
				$this->forget( (int) $row['user_id'] );
			}
		);
	}

	private static function enrolled( int $enrolment_id, int $user_id, int $course_id, int $org_id, int $bit ): void {
		do_action( 'rooster_lms_enrolled', $enrolment_id, $user_id, $course_id, $org_id, $bit );
	}

	private static function grant_changed( int $grant_id, int $org_id, int $user_id, int $course_id, GrantOutcome $outcome, Actor $actor ): void {
		do_action( 'rooster_lms_grant_changed', $grant_id, $org_id, $user_id, $course_id, $outcome->value, $actor->user_id );
	}

	private static function check_learner_actor( int $org_id, int $user_id, GrantSource $source, Actor $actor ): void {
		if ( $actor->is_learner() && ( GrantSource::SELF !== $source || 0 !== $org_id || $actor->user_id !== $user_id || $user_id <= 0 ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private static function check_staff_source( int $org_id, GrantSource $source, Actor $actor ): void {
		if ( GrantSource::STAFF === $source && ( 0 !== $org_id || ! $actor->is_trusted() ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	private static function active_mask( array $rows ): int {
		$mask = 0;
		foreach ( $rows as $row ) {
			if ( null === $row['revoked_at'] ) {
				$mask |= (int) $row['sources'];
			}
		}
		return $mask;
	}

	private static function promoted( int $before, int $after, ?Enrolment $enrolment ): bool {
		return null !== $enrolment && EnrolmentStatus::ACTIVE === $enrolment->status && 0 !== $before && ! GrantSource::counts( $before ) && GrantSource::counts( $after );
	}

	private function count_promoted( int $user_id, array $course_ids, array $enrolments, StatsBatch $batch ): void {
		if ( array() === $course_ids ) {
			return;
		}
		$statuses = array();
		foreach ( Db::rows( 'SELECT course_id, cycle, status FROM %i WHERE user_id = %d AND course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'progress' ), $user_id ), $course_ids ) ) as $row ) {
			$statuses[ (int) $row['course_id'] . ':' . (int) $row['cycle'] ] = (int) $row['status'];
		}
		foreach ( $course_ids as $course_id ) {
			$status = $statuses[ $course_id . ':' . $enrolments[ $course_id ]->cycle ] ?? 0;
			$batch->course( $course_id, 1, 1 === $status ? 1 : 0, 2 === $status ? 1 : 0 );
		}
	}

	private static function authorize( int $org_id, Actor $actor, int $user_id ): void {
		if ( $actor->is_learner() ) {
			return;
		}
		if ( $org_id <= 0 || $actor->is_trusted() || $actor->user_id <= 0 || OrgScope::for_user( $actor->user_id )->can_manage( $org_id ) ) {
			Authorize::org_write( $actor, $org_id );
			return;
		}
		self::authorize_members( $org_id, array( $user_id ), $actor );
	}

	public static function authorize_members( int $org_id, array $user_ids, Actor $actor ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || $org_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$scope = OrgScope::for_user( $actor->user_id );
		if ( $scope->can_manage( $org_id ) ) {
			return;
		}
		$scope->require_members( $org_id );
		$users = CourseRepository::ids( $user_ids );
		if ( array() === $users ) {
			return;
		}
		$units = array();
		foreach ( array_chunk( $users, 500 ) as $chunk ) {
			$rows = Db::rows( 'SELECT user_id, location_id FROM %i WHERE org_id = %d AND left_at IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') LOCK IN SHARE MODE', array_merge( array( Db::table( 'org_members' ), $org_id ), $chunk ) );
			foreach ( $rows as $row ) {
				$units[ (int) $row['user_id'] ] = (int) ( $row['location_id'] ?? 0 );
			}
		}
		$scope->prime_units( array_values( array_unique( array_filter( $units ) ) ) );
		$outside = array();
		foreach ( $users as $user_id ) {
			$unit = $units[ $user_id ] ?? 0;
			if ( $unit <= 0 || ! $scope->can_manage_unit( $org_id, $unit ) ) {
				$outside[] = $user_id;
			}
		}
		if ( array() !== $outside && $scope->multi_unit( $org_id ) ) {
			$placed  = Services::placement_repo()->for_members( $org_id, array_values( array_intersect( $outside, array_keys( $units ) ) ), $scope->unit_scope( $org_id, OrgScope::MANAGE_MASK ) );
			$outside = array_values( array_filter( $outside, static fn( int $u ): bool => array() === ( $placed[ $u ]['units'] ?? array() ) ) );
		}
		if ( array() !== $outside ) {
			DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'scope' ) );
		}
	}

	private function forget( int $user_id ): void {
		Services::grant_repo()->forget( $user_id );
		Services::enrolment_repo()->forget( $user_id );
		Services::progress_repo()->forget( $user_id );
		Services::gate()->forget();
		Services::visibility()->forget( $user_id );
		Services::visibility()->bump( true );
	}
}
