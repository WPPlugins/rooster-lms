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
use RoosterLMS\Domain\Uses;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CohortService {

	public const MAX_ASSIGN = 5000;

	private const CHUNK = 1000;

	public function create( int $org_id, int $course_id, string $name, string $starts_at, string $ends_at, Actor $actor, int $unit_id = 0 ): Cohort {
		self::intake_authority( $actor, $org_id, $unit_id );
		$name  = self::name( $name );
		$dates = self::dates( $starts_at, $ends_at );
		if ( null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $course_id <= 0 || null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'course' ) );
		}
		if ( ! ( Services::catalogue_repo()->contains( $org_id, array( $course_id ) )[ $course_id ] ?? false ) ) {
			DomainError::raise( ErrorCode::NOT_IN_CATALOGUE );
		}
		$unit_id = OfferingService::unit( $org_id, $unit_id );
		$cohort  = Transaction::run(
			static function () use ( $org_id, $course_id, $name, $dates, $actor, $unit_id ): Cohort {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d AND status <> %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$now = Transaction::now();
				Db::query( 'INSERT INTO %i (org_id, course_id, name, starts_at, ends_at, state, created_by, created_at, updated_at, unit_id) VALUES (%d, %d, %s, %s, %s, %d, %d, %s, %s, %d)', Db::table( 'cohorts' ), $org_id, $course_id, $name, $dates[0], $dates[1], Cohort::ACTIVE, max( 0, $actor->user_id ), $now, $now, $unit_id );
				$id = Db::insert_id();
				( new EventWriter() )->record( new Event( Verb::COHORT_CHANGED, $actor, 0, $course_id, 0, $org_id, 0, null, $id ) );
				return new Cohort( $id, $org_id, $course_id, $name, $dates[0], $dates[1], Cohort::ACTIVE, CohortKind::COURSE_INTAKE->value, $unit_id );
			}
		);
		Services::cohort_repo()->forget();
		Services::cohort_repo()->prime( $cohort );
		return $cohort;
	}

	public function update( int $id, string $name, string $starts_at, string $ends_at, Actor $actor, ?int &$sealed_repinned = null ): Cohort {
		$sealed_repinned = 0;
		$old             = $this->existing( $id );
		self::intake_authority( $actor, $old->org_id, $old->is_programme() ? 0 : $old->unit_id );
		$name   = self::name( $name );
		$dates  = self::dates( $starts_at, $ends_at );
		$result = Transaction::run(
			static function () use ( $id, $name, $dates, $actor ): array {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'cohorts' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old   = Cohort::from_row( $row );
				$moved = $old->starts_at !== $dates[0] || $old->ends_at !== $dates[1];
				if ( $old->name !== $name || $moved ) {
					Db::query( 'UPDATE %i SET name = %s, starts_at = %s, ends_at = %s, updated_at = %s WHERE id = %d', Db::table( 'cohorts' ), $name, $dates[0], $dates[1], Transaction::now(), $id );
					( new EventWriter() )->record( new Event( Verb::COHORT_CHANGED, $actor, 0, $old->course_id, 0, $old->org_id, 0, null, $id ) );
				}
				return array( $old->with( $name, $dates[0], $dates[1], $old->state ), $moved );
			}
		);
		Services::cohort_repo()->forget();
		Services::policy_resolver()->forget();
		if ( $result[1] ) {
			$sealed_repinned = Services::policies()->repin( 0, $result[0]->org_id, $id );
		}
		Services::cohort_repo()->prime( $result[0] );
		return $result[0];
	}

	public function archive( int $id, Actor $actor ): Cohort {
		$old = $this->existing( $id );
		self::intake_authority( $actor, $old->org_id, $old->is_programme() ? 0 : $old->unit_id );
		$cohort = Transaction::run(
			static function () use ( $id, $actor ): Cohort {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'cohorts' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old = Cohort::from_row( $row );
				if ( Cohort::ARCHIVED !== $old->state ) {
					Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'cohorts' ), Cohort::ARCHIVED, Transaction::now(), $id );
					( new EventWriter() )->record( new Event( Verb::COHORT_CHANGED, $actor, 0, $old->course_id, 0, $old->org_id, 0, null, $id ) );
				}
				return $old->with( $old->name, $old->starts_at, $old->ends_at, Cohort::ARCHIVED );
			}
		);
		Services::cohort_repo()->forget();
		Services::policy_resolver()->forget();
		Services::cohort_repo()->prime( $cohort );
		return $cohort;
	}

	public function restore( int $id, Actor $actor ): Cohort {
		$old = $this->existing( $id );
		self::intake_authority( $actor, $old->org_id, $old->is_programme() ? 0 : $old->unit_id );
		if ( ! $old->is_active() && $old->unit_id > 0 ) {
			OfferingService::unit( $old->org_id, $old->unit_id );
		}
		$org_id = $old->org_id;
		$cohort = Transaction::run(
			static function () use ( $id, $actor, $org_id ): Cohort {
			self::lock_org_for_restore( $org_id );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'cohorts' ), $id );
				if ( null === $row || $org_id !== (int) $row['org_id'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$old = Cohort::from_row( $row );
				if ( Cohort::ACTIVE !== $old->state ) {
					Db::query( 'UPDATE %i SET state = %d, updated_at = %s WHERE id = %d', Db::table( 'cohorts' ), Cohort::ACTIVE, Transaction::now(), $id );
					( new EventWriter() )->record( new Event( Verb::COHORT_CHANGED, $actor, 0, $old->course_id, 0, $old->org_id, 0, null, $id ) );
				}
				return $old->with( $old->name, $old->starts_at, $old->ends_at, Cohort::ACTIVE );
			}
		);
		Services::cohort_repo()->forget();
		Services::policy_resolver()->forget();
		Services::cohort_repo()->prime( $cohort );
		return $cohort;
	}

	public static function lock_org_for_restore( int $org_id ): void {
		$status = Db::value( 'SELECT status FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
		if ( null === $status || OrgStatus::DELETED->value === (int) $status ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( OrgStatus::ARCHIVED->value === (int) $status ) {
			DomainError::raise( ErrorCode::ORG_NOT_ACTIVE );
		}
	}

	public function delete( int $id, Actor $actor ): void {
		$old = $this->existing( $id );
		self::intake_authority( $actor, $old->org_id, $old->is_programme() ? 0 : $old->unit_id );
		Transaction::run(
			static function () use ( $id, $actor ): void {
			$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'cohorts' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$cohort    = Cohort::from_row( $row );
				$org       = $cohort->org_id;
				$grants    = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE cohort_id = %d LOCK IN SHARE MODE', Db::table( 'grants' ), $id );
				$members   = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE cohort_id = %d LOCK IN SHARE MODE', Db::table( 'cohort_members' ), $id );
				$attempts  = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE cohort_id = %d LOCK IN SHARE MODE', Db::table( 'attempts' ), $id );
				$policies  = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND cohort_id = %d LOCK IN SHARE MODE', Db::table( 'assessment_policies' ), $org, $id );
				$responses = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE org_id = %d AND cohort_id = %d LOCK IN SHARE MODE', Db::table( 'feedback_responses' ), $org, $id );
				$offerings = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE cohort_id = %d LOCK IN SHARE MODE', Db::table( 'offerings' ), $id );
				$invites   = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE target_cohort_id = %d LOCK IN SHARE MODE', Db::table( 'invitations' ), $id );
				Uses::refuse(
					$cohort->name,
					Uses::of(
						Uses::COHORT,
						$id,
						array(
							/* translators: %s: number of course assignments (a learner's course from the organisation). */
							Uses::line( sprintf( _n( 'set on %s course assignment', 'set on %s course assignments', $grants, 'rooster-lms' ), number_format_i18n( $grants ) ), $grants ),
							/* translators: %s: number of members, current or former. */
							Uses::line( sprintf( _n( 'joined by %s member', 'joined by %s members', $members, 'rooster-lms' ), number_format_i18n( $members ) ), $members ),
							/* translators: %s: number of quiz attempts. */
							Uses::line( sprintf( _n( 'used by %s quiz attempt', 'used by %s quiz attempts', $attempts, 'rooster-lms' ), number_format_i18n( $attempts ) ), $attempts ),
							/* translators: %s: number of exam rules. */
							Uses::line( sprintf( _n( 'given %s exam rule', 'given %s exam rules', $policies, 'rooster-lms' ), number_format_i18n( $policies ) ), $policies ),
							/* translators: %s: number of feedback responses. */
							Uses::line( sprintf( _n( 'named in %s feedback response', 'named in %s feedback responses', $responses, 'rooster-lms' ), number_format_i18n( $responses ) ), $responses ),
							/* translators: %s: number of offerings. */
							Uses::line( sprintf( _n( 'used by %s offering', 'used by %s offerings', $offerings, 'rooster-lms' ), number_format_i18n( $offerings ) ), $offerings ),
							/* translators: %s: number of invitations. */
							Uses::line( sprintf( _n( 'joined through %s invitation', 'joined through %s invitations', $invites, 'rooster-lms' ), number_format_i18n( $invites ) ), $invites ),
						)
					)
				);
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'cohorts' ), $id );
				Uses::deleted( Uses::COHORT, $id );
				( new EventWriter() )->record( new Event( Verb::COHORT_CHANGED, $actor, 0, $cohort->course_id, 0, $org, 0, null, $id ) );
			}
		);
		Services::cohort_repo()->forget();
		Services::policy_resolver()->forget();
	}

	public function assign( int $org_id, int $cohort_id, array $user_ids, Actor $actor, int $from_cohort = 0 ): ChangeResult {
		$unit_scope = self::unit_manager( $actor, $org_id );
		if ( null === $unit_scope ) {
			Authorize::org_write( $actor, $org_id );
		}
		$ids = CourseRepository::ids( $user_ids );
		if ( count( $ids ) > self::MAX_ASSIGN ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		Services::cohort_repo()->forget();
		$target = null;
		$from   = null;
		if ( $cohort_id > 0 ) {
			$target = $this->in_org( $cohort_id, $org_id );
			if ( $target->is_programme() ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
			}
			if ( ! $target->is_active() ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
			}
		} elseif ( $from_cohort > 0 ) {
			$from = $this->in_org( $from_cohort, $org_id );
			if ( $from->is_programme() ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
			}
		}
		$in_scope = SqlPart::of( '' );
		if ( null !== $unit_scope ) {
			$cohort = $target ?? $from;
			if ( null === $cohort || $cohort->unit_id <= 0 ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
			Authorize::unit_write( $actor, $org_id, $cohort->unit_id );
			$in_scope = $unit_scope->member_where( $org_id, '', OrgScope::MANAGE_MASK );
		}
		if ( array() === $ids ) {
			return ChangeResult::none();
		}
		$restricted = ! $actor->is_trusted() && ! $actor->is_site_admin();
		if ( $restricted ) {
			ProtectedAccounts::prime( $ids );
			foreach ( $ids as $user_id ) {
				ProtectedAccounts::assert_manageable( $user_id, $actor );
			}
		}
		$changed = (int) Transaction::run(
			static function () use ( $org_id, $cohort_id, $ids, $actor, $restricted, $target, $from, $in_scope ): int {
				global $wpdb;
				$members = array();
				foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
					foreach ( Db::col( SqlPart::of( 'SELECT user_id' )->add( SqlPart::of( ' FROM %i WHERE org_id = %d AND left_at IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_members' ), $org_id ), $chunk ) ) )->add( $in_scope->add( ' ORDER BY user_id LOCK IN SHARE MODE' ) ) ) as $user_id ) {
						$members[ (int) $user_id ] = true;
					}
				}
				if ( $restricted ) {
					foreach ( $ids as $user_id ) {
						if ( ! isset( $members[ $user_id ] ) ) {
							DomainError::raise( ErrorCode::FORBIDDEN, array( 'user_id' => $user_id ) );
						}
					}
				}
				if ( null !== $target ) {
					$match = array( $target->course_id, -1, $target->id );
				} elseif ( null !== $from ) {
					$match = array( $from->course_id, $from->id, 0 );
				} else {
					$match = array( 0, -1, 0 );
				}
				$grants = array();
				foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
					$rows = Db::rows( 'SELECT id, user_id, course_id, cohort_id FROM %i WHERE org_id = %d AND revoked_at IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND ( %d = 0 OR course_id = %d ) AND ( %d = -1 OR cohort_id = %d ) AND cohort_id <> %d ORDER BY id FOR UPDATE', array_merge( array( Db::table( 'grants' ), $org_id ), $chunk, array( $match[0], $match[0], $match[1], $match[1], $match[2] ) ) );
					foreach ( $rows as $row ) {
						if ( isset( $members[ (int) $row['user_id'] ] ) ) {
							$grants[] = $row;
						}
					}
				}
				if ( null !== $target ) {
					$state = Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'cohorts' ), $target->id );
					if ( null === $state ) {
						DomainError::raise( ErrorCode::NOT_FOUND );
					}
					if ( Cohort::ACTIVE !== (int) $state ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
					}
				}
				if ( array() === $grants ) {
					return 0;
				}
				$joined = array();
				$left   = array();
				foreach ( $grants as $row ) {
					if ( $cohort_id > 0 ) {
						$joined[ (int) $row['user_id'] ] = true;
					}
					if ( (int) $row['cohort_id'] > 0 ) {
						$left[ (int) $row['cohort_id'] ][ (int) $row['user_id'] ] = true;
					}
				}
				if ( array() !== $joined ) {
					self::membership_changed( $cohort_id, array_keys( $joined ), true );
				}
				foreach ( $left as $old_cohort => $users ) {
					self::membership_changed( (int) $old_cohort, array_keys( $users ), false );
				}
				$writer = new EventWriter();
				foreach ( array_chunk( $grants, self::CHUNK ) as $chunk ) {
					$grant_ids = array_map( static fn( array $r ): int => (int) $r['id'], $chunk );
					Db::query( 'UPDATE %i SET cohort_id = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $grant_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'grants' ), $cohort_id ), $grant_ids ) );
					$events = array();
					foreach ( $chunk as $row ) {
						$events[] = $cohort_id > 0
							? new Event( Verb::COHORT_CHANGED, $actor, (int) $row['user_id'], (int) $row['course_id'], 0, $org_id, 0, 1.0, $cohort_id )
							: new Event( Verb::COHORT_CHANGED, $actor, (int) $row['user_id'], (int) $row['course_id'], 0, $org_id, 0, 0.0, (int) $row['cohort_id'] );
					}
					$writer->record( ...$events );
				}
				return count( $grants );
			}
		);
		Services::cohort_repo()->forget();
		Services::policy_resolver()->forget();
		return 0 === $changed ? ChangeResult::none() : new ChangeResult( true, false, '', $changed, 0, 0 );
	}

	public function create_programme( int $org_id, int $unit_id, int $programme_id, string $name, string $starts_at, string $ends_at, Actor $actor ): Cohort {
		Authorize::org_write( $actor, $org_id );
		$name  = self::name( $name );
		$dates = self::dates( $starts_at, $ends_at );
		if ( $programme_id <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'programme' ) );
		}
		if ( null === Services::org_repo()->get( $org_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$unit_id = OfferingService::unit( $org_id, $unit_id );
		$cohort  = Transaction::run(
			static function () use ( $org_id, $unit_id, $programme_id, $name, $dates, $actor ): Cohort {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d AND status <> %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id, OrgStatus::DELETED->value ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$now = Transaction::now();
				Db::query( 'INSERT INTO %i (org_id, course_id, name, starts_at, ends_at, state, created_by, created_at, updated_at, kind, unit_id, programme_id) VALUES (%d, 0, %s, %s, %s, %d, %d, %s, %s, %d, %d, %d)', Db::table( 'cohorts' ), $org_id, $name, $dates[0], $dates[1], Cohort::ACTIVE, max( 0, $actor->user_id ), $now, $now, CohortKind::PROGRAMME->value, $unit_id, $programme_id );
				$id = Db::insert_id();
				( new EventWriter() )->record( new Event( Verb::COHORT_CHANGED, $actor, 0, 0, 0, $org_id, 0, null, $id ) );
				return new Cohort( $id, $org_id, 0, $name, $dates[0], $dates[1], Cohort::ACTIVE, CohortKind::PROGRAMME->value, $unit_id, $programme_id );
			}
		);
		Services::cohort_repo()->forget();
		Services::cohort_repo()->prime( $cohort );
		return $cohort;
	}

	public function join( int $cohort_id, array $user_ids, Actor $actor ): ChangeResult {
		return $this->membership( $cohort_id, $user_ids, $actor, true );
	}

	public function leave( int $cohort_id, array $user_ids, Actor $actor ): ChangeResult {
		return $this->membership( $cohort_id, $user_ids, $actor, false );
	}

	public static function leave_all_in_org( int $org_id, int $user_id, Actor $actor ): int {
		if ( $org_id <= 0 || $user_id <= 0 ) {
			return 0;
		}
		$cohorts = array_map( 'intval', Db::col( 'SELECT cohort_id FROM %i WHERE user_id = %d AND left_at IS NULL ORDER BY cohort_id FOR UPDATE', Db::table( 'cohort_members' ), $user_id ) );
		if ( array() === $cohorts ) {
			return 0;
		}
		$known   = Services::cohort_repo()->get_many( $cohorts );
		$cohorts = array_values( array_filter( $cohorts, static fn( int $id ): bool => isset( $known[ $id ] ) && $known[ $id ]->org_id === $org_id ) );
		if ( array() === $cohorts ) {
			return 0;
		}
		Db::query( 'UPDATE %i SET left_at = %s WHERE user_id = %d AND left_at IS NULL AND cohort_id IN (' . implode( ',', array_fill( 0, count( $cohorts ), '%d' ) ) . ')', array_merge( array( Db::table( 'cohort_members' ), Transaction::now(), $user_id ), $cohorts ) );
		$events = array();
		foreach ( $cohorts as $cohort_id ) {
			$events[] = new Event( Verb::COHORT_CHANGED, $actor, $user_id, 0, 0, $org_id, 0, 0.0, $cohort_id );
			self::membership_changed( $cohort_id, array( $user_id ), false );
		}
		( new EventWriter() )->record( ...$events );
		Services::cohort_repo()->forget();
		Services::policy_resolver()->forget();
		return count( $cohorts );
	}

	public static function membership_changed( int $cohort_id, array $user_ids, bool $joined ): void {
		$user_ids = CourseRepository::ids( $user_ids );
		if ( $cohort_id <= 0 || array() === $user_ids ) {
			return;
		}
		sort( $user_ids );
		Transaction::after_commit(
			static function () use ( $cohort_id, $user_ids, $joined ): void {
				do_action( 'rooster_lms_cohort_membership_changed', $cohort_id, $user_ids, $joined );
			}
		);
	}

	private static function unit_manager( Actor $actor, int $org_id ): ?OrgScope {
		if ( $actor->is_trusted() || $actor->is_learner() || $actor->user_id <= 0 ) {
			return null;
		}
		$scope = OrgScope::for_user( $actor->user_id );
		if ( $scope->is_site_wide() || $scope->can_manage( $org_id ) ) {
			return null;
		}
		return array() === ( $scope->unit_scope( $org_id, OrgScope::MANAGE_MASK ) ?? array() ) ? null : $scope;
	}

	private static function intake_authority( Actor $actor, int $org_id, int $unit_id ): void {
		if ( $unit_id > 0 && null !== self::unit_manager( $actor, $org_id ) ) {
			Authorize::unit_write( $actor, $org_id, $unit_id );
			return;
		}
		Authorize::org_write( $actor, $org_id );
	}

	private function membership( int $cohort_id, array $user_ids, Actor $actor, bool $join ): ChangeResult {
		$cohort = $this->existing( $cohort_id );
		Authorize::org_write( $actor, $cohort->org_id );
		if ( ! $cohort->is_programme() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
		}
		if ( $join && ! $cohort->is_active() ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
		}
		$ids = CourseRepository::ids( $user_ids );
		if ( count( $ids ) > self::MAX_ASSIGN ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		if ( array() === $ids ) {
			return ChangeResult::none();
		}
		sort( $ids );
		$restricted = ! $actor->is_trusted() && ! $actor->is_site_admin();
		if ( $restricted ) {
			ProtectedAccounts::prime( $ids );
			foreach ( $ids as $user_id ) {
				ProtectedAccounts::assert_manageable( $user_id, $actor );
			}
		}
		$changed = Transaction::run(
			static function () use ( $cohort, $ids, $actor, $restricted, $join ): array {
				global $wpdb;
				$org_id  = $cohort->org_id;
				$members = array();
				if ( $join ) {
					foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
						foreach ( Db::col( 'SELECT user_id FROM %i WHERE org_id = %d AND left_at IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY user_id LOCK IN SHARE MODE', array_merge( array( Db::table( 'org_members' ), $org_id ), $chunk ) ) as $user_id ) {
							$members[ (int) $user_id ] = true;
						}
					}
					if ( $restricted ) {
						foreach ( $ids as $user_id ) {
							if ( ! isset( $members[ $user_id ] ) ) {
								DomainError::raise( ErrorCode::FORBIDDEN, array( 'user_id' => $user_id ) );
							}
						}
					}
				}
				$state = Db::value( 'SELECT state FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'cohorts' ), $cohort->id );
				if ( null === $state ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( $join && Cohort::ACTIVE !== (int) $state ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
				}
				$current = array();
				foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
					foreach ( Db::rows( 'SELECT user_id, left_at FROM %i WHERE cohort_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY user_id FOR UPDATE', array_merge( array( Db::table( 'cohort_members' ), $cohort->id ), $chunk ) ) as $row ) {
						$current[ (int) $row['user_id'] ] = null === $row['left_at'];
					}
				}
				$now  = Transaction::now();
				$done = array();
				if ( $join ) {
					foreach ( $ids as $user_id ) {
						if ( isset( $members[ $user_id ] ) && true !== ( $current[ $user_id ] ?? false ) ) {
							$done[] = $user_id;
						}
					}
					foreach ( array_chunk( $done, self::CHUNK ) as $chunk ) {
						$values = array();
						foreach ( $chunk as $user_id ) {
							$values[] = SqlPart::of( '(%d, %d, %s, NULL, %d)', $cohort->id, $user_id, $now, max( 0, $actor->user_id ) );
						}
						Db::query( SqlPart::of( 'INSERT INTO %i (cohort_id, user_id, joined_at, left_at, added_by) VALUES ', Db::table( 'cohort_members' ) )->add( SqlPart::join( ', ', $values )->add( ' ON DUPLICATE KEY UPDATE joined_at = VALUES(joined_at), added_by = VALUES(added_by), left_at = NULL' ) ) );
					}
				} else {
					foreach ( $ids as $user_id ) {
						if ( true === ( $current[ $user_id ] ?? false ) ) {
							$done[] = $user_id;
						}
					}
					foreach ( array_chunk( $done, self::CHUNK ) as $chunk ) {
						Db::query( 'UPDATE %i SET left_at = %s WHERE cohort_id = %d AND left_at IS NULL AND user_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Db::table( 'cohort_members' ), $now, $cohort->id ), $chunk ) );
					}
				}
				if ( array() === $done ) {
					return array();
				}
				$writer = new EventWriter();
				foreach ( array_chunk( $done, self::CHUNK ) as $chunk ) {
					$events = array();
					foreach ( $chunk as $user_id ) {
						$events[] = new Event( Verb::COHORT_CHANGED, $actor, $user_id, 0, 0, $org_id, 0, $join ? 1.0 : 0.0, $cohort->id );
					}
					$writer->record( ...$events );
				}
				self::membership_changed( $cohort->id, $done, $join );
				return $done;
			}
		);
		Services::cohort_repo()->forget();
		Services::policy_resolver()->forget();
		return array() === $changed ? ChangeResult::none() : new ChangeResult( true, false, '', count( $changed ), 0, 0 );
	}

	private function in_org( int $id, int $org_id ): Cohort {
		$cohort = $this->existing( $id );
		if ( $cohort->org_id !== $org_id ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $cohort;
	}

	private function existing( int $id ): Cohort {
		Services::cohort_repo()->forget();
		$cohort = Services::cohort_repo()->get( $id );
		if ( null === $cohort ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $cohort;
	}

	private static function dates( string $starts_at, string $ends_at ): array {
		$starts = self::utc( $starts_at );
		$ends   = self::utc( $ends_at );
		if ( null === $starts || null === $ends || strcmp( $ends, $starts ) <= 0 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'dates' ) );
		}
		return array( $starts, $ends );
	}

	public static function utc( string $value ): ?string {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', trim( $value ), $m ) ) {
			return null;
		}
		$second = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 || $second > 59 || (int) $m[1] < 1971 ) {
			return null;
		}
		return sprintf( '%s-%s-%s %s:%s:%02d', $m[1], $m[2], $m[3], $m[4], $m[5], $second );
	}

	private static function name( string $name ): string {
		$name = mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'name' ) );
		}
		return $name;
	}
}
