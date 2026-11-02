<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Uses;
use RoosterLMS\Enrolment\ChangeResult;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class JobRoleService {

	public function create( string $name, string $slug, Actor $actor ): JobRole {
		Authorize::site_admin( $actor );
		$name = self::name( $name );
		$slug = OrgService::slug( '' !== trim( $slug ) ? $slug : $name );
		if ( '' === $name || '' === $slug ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		try {
			$role = Transaction::run(
				static function () use ( $name, $slug ): JobRole {
				if ( null !== Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', Db::table( 'job_roles' ), $slug ) ) {
						DomainError::raise( ErrorCode::SLUG_TAKEN );
					}
					$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i FOR UPDATE', Db::table( 'job_roles' ) ) + 1;
					Db::query( 'INSERT INTO %i (slug, position, name, state) VALUES (%s, %d, %s, %d)', Db::table( 'job_roles' ), $slug, $position, $name, JobRole::ACTIVE );
					return new JobRole( Db::insert_id(), $slug, $name, $position, JobRole::ACTIVE );
				}
			);
		} catch ( DbError $e ) {
			if ( 1062 === $e->errno ) {
				DomainError::raise( ErrorCode::SLUG_TAKEN );
			}
			throw $e;
		}
		$this->forget();
		Services::strings()->register( TextObject::JOB_ROLE, $role->id, $role->name );
		return $role;
	}

	public function rename( int $id, string $name, Actor $actor ): JobRole {
		Authorize::site_admin( $actor );
		$name = self::name( $name );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$previous = '';
		$role     = Transaction::run(
			function () use ( $id, $name, &$previous ): JobRole {
			$old      = $this->locked( $id );
				$previous = $old->name;
				if ( $old->name !== $name ) {
					Db::query( 'UPDATE %i SET name = %s WHERE id = %d', Db::table( 'job_roles' ), $name, $id );
				}
				return new JobRole( $id, $old->slug, $name, $old->position, $old->state );
			}
		);
		$this->forget();
		Services::strings()->register( TextObject::JOB_ROLE, $id, $name, '', $previous );
		return $role;
	}

	public function reorder( array $ids, Actor $actor ): void {
		Authorize::site_admin( $actor );
		$ids = array_values( array_map( 'intval', $ids ) );
		Transaction::run(
			static function () use ( $ids ): void {
			$current = array();
				foreach ( Db::rows( 'SELECT id, position FROM %i ORDER BY id FOR UPDATE', Db::table( 'job_roles' ) ) as $row ) {
					$current[ (int) $row['id'] ] = (int) $row['position'];
				}
				$sorted = $ids;
				sort( $sorted );
				$have = array_keys( $current );
				sort( $have );
				if ( count( $ids ) !== count( array_unique( $ids ) ) || $sorted !== $have ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'set_mismatch' ) );
				}
				foreach ( $ids as $i => $id ) {
					if ( $current[ $id ] !== $i + 1 ) {
						Db::query( 'UPDATE %i SET position = %d WHERE id = %d', Db::table( 'job_roles' ), $i + 1, $id );
					}
				}
			}
		);
		$this->forget();
	}

	public function archive( int $id, Actor $actor ): JobRole {
		Authorize::site_admin( $actor );
		$role = Transaction::run(
			function () use ( $id ): JobRole {
			$old = $this->locked( $id );
				if ( JobRole::ARCHIVED !== $old->state ) {
					Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'job_roles' ), JobRole::ARCHIVED, $id );
				}
				return new JobRole( $id, $old->slug, $old->name, $old->position, JobRole::ARCHIVED );
			}
		);
		$this->forget();
		return $role;
	}

	public function restore( int $id, Actor $actor ): JobRole {
		Authorize::site_admin( $actor );
		$role = Transaction::run(
			function () use ( $id ): JobRole {
			$old = $this->locked( $id );
				if ( JobRole::ACTIVE !== $old->state ) {
					Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'job_roles' ), JobRole::ACTIVE, $id );
				}
				return new JobRole( $id, $old->slug, $old->name, $old->position, JobRole::ACTIVE );
			}
		);
		$this->forget();
		return $role;
	}

	public function uses( int $id ): array {
		$members   = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE job_role_id = %d FOR UPDATE', Db::table( 'org_members' ), $id );
		$rules     = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE job_role_id = %d FOR UPDATE', Db::table( 'access_rules' ), $id );
		$audiences = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE job_role_id = %d FOR UPDATE', Db::table( 'audience_job_roles' ), $id );
		return Uses::of(
			Uses::JOB_ROLE,
			$id,
			array(
				/* translators: %s: number of members of organisations, current or former. */
				Uses::line( sprintf( _n( 'held by %s member (current or former)', 'held by %s members (current or former)', $members, 'rooster-lms' ), number_format_i18n( $members ) ), $members ),
				/* translators: %s: number of access rules. */
				Uses::line( sprintf( _n( 'used by %s access rule', 'used by %s access rules', $rules, 'rooster-lms' ), number_format_i18n( $rules ) ), $rules ),
				/* translators: %s: number of audiences. */
				Uses::line( sprintf( _n( 'part of %s audience', 'part of %s audiences', $audiences, 'rooster-lms' ), number_format_i18n( $audiences ) ), $audiences ),
			)
		);
	}

	public function delete( int $id, Actor $actor ): void {
		Authorize::site_admin( $actor );
		if ( $id <= 0 ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Transaction::run(
			function () use ( $id ): void {
			$role = $this->locked( $id );
				Uses::refuse( $role->name, $this->uses( $id ) );
				Db::query( 'DELETE FROM %i WHERE job_role_id = %d', Db::table( 'org_job_roles' ), $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'job_roles' ), $id );
				Uses::deleted( Uses::JOB_ROLE, $id );
			}
		);
		$this->forget();
	}

	public function set_org_roles( int $org_id, array $job_role_ids, Actor $actor, string $confirm = '' ): ChangeResult {
		Authorize::org_write( $actor, $org_id );
		$want = CourseRepository::ids( $job_role_ids );
		sort( $want );
		$repo    = Services::job_role_repo();
		$current = $repo->org_ids( $org_id );
		$known   = $repo->get_many( $want );
		foreach ( $want as $id ) {
			if ( ! isset( $known[ $id ] ) ) {
				DomainError::raise( ErrorCode::NOT_FOUND, array( 'job_role_id' => $id ) );
			}
			if ( ! $known[ $id ]->is_active() && ! in_array( $id, $current, true ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'archived' ) );
			}
		}
		$removed = array_values( array_diff( $current, $want ) );
		$added   = array_values( array_diff( $want, $current ) );
		if ( array() === $removed && array() === $added ) {
			return ChangeResult::none();
		}
		$programme = Services::programme();
		$learners  = array() === $removed ? array() : $programme->learners_with_roles( $org_id, $removed );
		if ( array() !== $learners ) {
			$pairs = array();
			foreach ( $removed as $role ) {
				$pairs[ $role ] = $programme->job_role_courses( $org_id, $role );
			}
			$estimate = $programme->estimate( $org_id, $pairs, 'job_roles' );
			if ( $estimate->needs_confirmation && ! hash_equals( $estimate->confirm, $confirm ) ) {
				return $estimate;
			}
		}
		$cleared = Transaction::run(
			static function () use ( $org_id, $removed, $added, $want, $actor ): array {
				global $wpdb;
				if ( ! self::hold( $added ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'job_role' ) );
				}
				$cleared = array();
				if ( array() !== $removed ) {
					$cleared = array_map(
						'intval',
						Db::col(

								'SELECT user_id FROM %i WHERE org_id = %d AND job_role_id IN (' . implode( ',', array_fill( 0, count( $removed ), '%d' ) ) . ') AND left_at IS NULL ORDER BY user_id FOR UPDATE',
								array_merge( array( Db::table( 'org_members' ), $org_id ), $removed )

						)
					);
				}
				$org = Db::row( 'SELECT status FROM %i WHERE id = %d LOCK IN SHARE MODE', Db::table( 'orgs' ), $org_id );
				if ( null === $org || OrgStatus::DELETED->value === (int) $org['status'] ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Db::rows( 'SELECT job_role_id FROM %i WHERE org_id = %d ORDER BY job_role_id FOR UPDATE', Db::table( 'org_job_roles' ), $org_id );
				if ( array() !== $removed ) {
					Db::query( 'DELETE FROM %i WHERE org_id = %d AND job_role_id IN (' . implode( ',', array_fill( 0, count( $removed ), '%d' ) ) . ')', array_merge( array( Db::table( 'org_job_roles' ), $org_id ), $removed ) );
				}
				if ( array() !== $added ) {
					$values = array();
					foreach ( $added as $role ) {
						$values[] = SqlPart::of( '(%d, %d)', $org_id, $role );
					}
					Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (org_id, job_role_id) VALUES ', Db::table( 'org_job_roles' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
				$events = array( new Event( Verb::ORG_JOB_ROLES_CHANGED, $actor, 0, 0, 0, $org_id, 0, (float) count( $want ) ) );
				if ( array() !== $cleared ) {
					Db::query(

							'UPDATE %i SET job_role_id = NULL WHERE org_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $cleared ), '%d' ) ) . ')',
							array_merge( array( Db::table( 'org_members' ), $org_id ), $cleared )

					);
					foreach ( $cleared as $user_id ) {
						$events[] = new Event( Verb::MEMBER_UPDATED, $actor, $user_id, 0, 0, $org_id, 0, 1.0 );
					}
				}
				( new EventWriter() )->record( ...$events );
				return $cleared;
			}
		);
		$this->forget();
		Services::member_repo()->forget_all();
		Services::programme_gate()->forget();
		return array() === $cleared ? ChangeResult::none() : $programme->apply( $org_id, $cleared, $actor );
	}

	public static function hold( array $ids ): bool {
		$ids = CourseRepository::ids( $ids );
		if ( array() === $ids ) {
			return true;
		}
		$found = Db::col( 'SELECT id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') LOCK IN SHARE MODE', array_merge( array( Db::table( 'job_roles' ) ), $ids ) );
		return count( $found ) === count( $ids );
	}

	private function forget(): void {
		Services::job_role_repo()->forget();
	}

	private function locked( int $id ): JobRole {
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'job_roles' ), $id );
		if ( null === $row ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return JobRole::from_row( $row );
	}

	private static function name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
	}
}
