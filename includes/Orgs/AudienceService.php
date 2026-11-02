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

final class AudienceService {

	public function create( string $name, string $slug, array $job_role_ids, Actor $actor ): Audience {
		Authorize::site_admin( $actor );
		$name  = self::name( $name );
		$slug  = OrgService::slug( '' !== trim( $slug ) ? $slug : $name );
		$roles = $this->roles( $job_role_ids );
		if ( '' === $name || '' === $slug ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		try {
			$audience = Transaction::run(
				static function () use ( $name, $slug, $roles ): Audience {
				if ( null !== Db::value( 'SELECT id FROM %i WHERE slug = %s FOR UPDATE', Db::table( 'audiences' ), $slug ) ) {
						DomainError::raise( ErrorCode::SLUG_TAKEN );
					}
					$position = (int) Db::value( 'SELECT COALESCE(MAX(position), 0) FROM %i FOR UPDATE', Db::table( 'audiences' ) ) + 1;
					Db::query( 'INSERT INTO %i (slug, position, name) VALUES (%s, %d, %s)', Db::table( 'audiences' ), $slug, $position, $name );
					$id = Db::insert_id();
					self::write_roles( $id, $roles );
					return new Audience( $id, $slug, $name, $position, $roles );
				}
			);
		} catch ( DbError $e ) {
			if ( 1062 === $e->errno ) {
				DomainError::raise( ErrorCode::SLUG_TAKEN );
			}
			throw $e;
		}
		Services::audience_repo()->forget();
		Services::strings()->register( TextObject::AUDIENCE, $audience->id, $audience->name );
		return $audience;
	}

	public function update( int $id, string $name, array $job_role_ids, Actor $actor, string $confirm = '' ): ChangeResult {
		Authorize::site_admin( $actor );
		$old   = $this->existing( $id );
		$name  = self::name( $name );
		$roles = $this->roles( $job_role_ids );
		if ( '' === $name ) {
			DomainError::raise( ErrorCode::INVALID );
		}
		$removed = array_values( array_diff( $old->job_role_ids, $roles ) );
		$added   = array_values( array_diff( $roles, $old->job_role_ids ) );
		$courses = $this->courses_of( $id );
		$check   = $this->check( $id, $courses, $removed, 'audience:' . $id, $confirm );
		if ( null !== $check ) {
			return $check;
		}
		Transaction::run(
			static function () use ( $id, $name, $roles, $old ): void {
			Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'audiences' ), $id );
				if ( $old->name !== $name ) {
					Db::query( 'UPDATE %i SET name = %s WHERE id = %d', Db::table( 'audiences' ), $name, $id );
				}
				self::write_roles( $id, $roles );
			}
		);
		Services::audience_repo()->forget();
		Services::strings()->register( TextObject::AUDIENCE, $id, $name, '', $old->name );
		return $this->reconcile( $courses, array_merge( $removed, $added ) );
	}

	public function archive( int $id, Actor $actor ): Audience {
		return $this->set_state( $id, Audience::ARCHIVED, $actor );
	}

	public function restore( int $id, Actor $actor ): Audience {
		return $this->set_state( $id, Audience::ACTIVE, $actor );
	}

	public function uses( int $id, bool $lock = false ): array {
		global $wpdb;
		$courses = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE audience_id = %d', Db::table( 'course_audiences' ), $id )->add( ( $lock ? ' FOR UPDATE' : '' ) ) );
		return Uses::of(
			Uses::AUDIENCE,
			$id,
			array(
				/* translators: %s: number of courses. */
				Uses::line( sprintf( _n( 'addressed by %s course', 'addressed by %s courses', $courses, 'rooster-lms' ), number_format_i18n( $courses ) ), $courses ),
			)
		);
	}

	public function delete( int $id, Actor $actor, string $confirm = '' ): ChangeResult {
		unset( $confirm );
		Authorize::site_admin( $actor );
		$old = $this->existing( $id );
		Transaction::run(
			function () use ( $id, $old ): void {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'audiences' ), $id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				Uses::refuse( $old->name, $this->uses( $id, true ) );
				Db::query( 'DELETE FROM %i WHERE audience_id = %d', Db::table( 'audience_job_roles' ), $id );
				Db::query( 'DELETE FROM %i WHERE id = %d', Db::table( 'audiences' ), $id );
				Uses::deleted( Uses::AUDIENCE, $id );
			}
		);
		Services::audience_repo()->forget();
		return ChangeResult::none();
	}

	private function set_state( int $id, int $state, Actor $actor ): Audience {
		Authorize::site_admin( $actor );
		Transaction::run(
			static function () use ( $id, $state ): void {
			$row = Db::row( 'SELECT state FROM %i WHERE id = %d FOR UPDATE', Db::table( 'audiences' ), $id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( (int) $row['state'] !== $state ) {
					Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'audiences' ), $state, $id );
				}
			}
		);
		return $this->existing( $id );
	}

	public function set_course_audiences( int $course_id, array $audience_ids, Actor $actor, string $confirm = '' ): ChangeResult {
		return $this->write_course_audiences( array( $course_id => $audience_ids ), $actor, $confirm, true );
	}

	public function set_courses_audiences( array $want_by_course, Actor $actor, string $confirm = '' ): ChangeResult {
		return $this->write_course_audiences( $want_by_course, $actor, $confirm, false );
	}

	private function write_course_audiences( array $want_by_course, Actor $actor, string $confirm, bool $site_admin_skips ): ChangeResult {
		$course_ids = CourseRepository::ids( array_keys( $want_by_course ) );
		$courses    = Services::course_repo()->get_many( $course_ids );
		foreach ( $course_ids as $course_id ) {
			if ( ! isset( $courses[ $course_id ] ) ) {
				DomainError::raise( ErrorCode::NOT_FOUND, array( 'course_id' => $course_id ) );
			}
			if ( ! $actor->is_trusted() && ! ( $site_admin_skips && $actor->is_site_admin() ) ) {
				Authorize::edit_post( $actor, $courses[ $course_id ]->home_post_id );
			}
		}
		$current = Services::audience_repo()->for_courses( $course_ids );
		$changes = array();
		foreach ( $course_ids as $course_id ) {
			$want  = CourseRepository::ids( $want_by_course[ $course_id ] );
			$known = Services::audience_repo()->get_many( $want );
			$have  = $current[ $course_id ] ?? array();
			foreach ( $want as $id ) {
				if ( ! isset( $known[ $id ] ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND, array( 'audience_id' => $id ) );
				}
				if ( ! $known[ $id ]->is_active() && ! in_array( $id, $have, true ) ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason'      => 'archived',
							'audience_id' => $id,
						)
					);
				}
			}
			sort( $want );
			if ( $have !== $want ) {
				$changes[ $course_id ] = array(
					'want' => $want,
					'have' => $have,
				);
			}
		}
		if ( array() === $changes ) {
			return ChangeResult::none();
		}
		$roles_of = static function ( array $ids ): array {
			$out = array();
			foreach ( Services::audience_repo()->get_many( $ids ) as $audience ) {
				$out = array_merge( $out, $audience->job_role_ids );
			}
			return array_values( array_unique( $out ) );
		};
		$touched  = array();
		$by_org   = array();
		$added    = array();
		foreach ( $changes as $course_id => $change ) {
			$before  = $roles_of( $change['have'] );
			$after   = $roles_of( $change['want'] );
			$lost    = array_values( array_diff( $before, $after ) );
			$touched = array_merge( $touched, $lost, array_diff( $after, $before ) );
			$added   = array_merge( $added, array_diff( $change['want'], $change['have'] ) );
			if ( array() === $lost ) {
				continue;
			}
			foreach ( $this->orgs_with( array( $course_id ) ) as $org_id ) {
				foreach ( $lost as $role ) {
					if ( ! in_array( $course_id, $this->matrix_courses( $org_id, $role ), true ) ) {
						$by_org[ $org_id ][ $role ][] = $course_id;
					}
				}
			}
		}
		if ( array() !== $by_org ) {
			ksort( $by_org );
			$estimate = Services::programme()->estimate_many( $by_org, 'course_audiences:' . implode( ',', array_keys( $changes ) ) );
			if ( $estimate->needs_confirmation && ! hash_equals( $estimate->confirm, $confirm ) ) {
				return $estimate;
			}
		}
		$added = CourseRepository::ids( $added );
		Transaction::run(
			static function () use ( $changes, $added, $actor ): void {
				global $wpdb;
				if ( array() !== $added ) {
					$states = Db::rows( 'SELECT id, state FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $added ), '%d' ) ) . ') LOCK IN SHARE MODE', array_merge( array( Db::table( 'audiences' ) ), $added ) );
					$by_id  = array_column( $states, 'state', 'id' );
					foreach ( $added as $id ) {
						if ( ! isset( $by_id[ $id ] ) ) {
							DomainError::raise( ErrorCode::NOT_FOUND, array( 'audience_id' => $id ) );
						}
						if ( Audience::ACTIVE !== (int) $by_id[ $id ] ) {
							DomainError::raise(
								ErrorCode::INVALID,
								array(
									'reason'      => 'archived',
									'audience_id' => $id,
								)
							);
						}
					}
				}
				foreach ( $changes as $course_id => $change ) {
					Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id );
					Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'course_audiences' ), $course_id );
					if ( array() !== $change['want'] ) {
						$values = array();
						foreach ( $change['want'] as $audience_id ) {
							$values[] = SqlPart::of( '(%d, %d)', $course_id, $audience_id );
						}
						Db::query( SqlPart::of( 'INSERT INTO %i (course_id, audience_id) VALUES ', Db::table( 'course_audiences' ) )->add( SqlPart::join( ', ', $values ) ) );
					}
					( new EventWriter() )->record( new Event( Verb::COURSE_AUDIENCES_CHANGED, $actor, 0, (int) $course_id, 0, 0, 0, (float) count( $change['want'] ) ) );
				}
			}
		);
		Services::audience_repo()->forget();
		return $this->reconcile( array_keys( $changes ), array_values( array_unique( $touched ) ) );
	}

	private function check( int $audience_id, array $courses, array $lost_roles, string $kind, string $confirm ): ?ChangeResult {
		if ( array() === $courses || array() === $lost_roles ) {
			return null;
		}
		$by_org = array();
		foreach ( $this->orgs_with( $courses ) as $org_id ) {
			$catalogue = Services::catalogue_repo()->contains( $org_id, $courses );
			$pairs     = array();
			foreach ( $lost_roles as $role ) {
				$keep = array_flip( Services::programme()->job_role_courses( $org_id, $role, $audience_id ) );
				foreach ( $courses as $course_id ) {
					if ( ( $catalogue[ $course_id ] ?? false ) && ! isset( $keep[ $course_id ] ) ) {
						$pairs[ $role ][] = $course_id;
					}
				}
			}
			if ( array() !== $pairs ) {
				$by_org[ $org_id ] = $pairs;
			}
		}
		if ( array() === $by_org ) {
			return null;
		}
		$estimate = Services::programme()->estimate_many( $by_org, $kind );
		return $estimate->needs_confirmation && ! hash_equals( $estimate->confirm, $confirm ) ? $estimate : null;
	}

	private function reconcile( array $courses, array $roles ): ChangeResult {
		$roles = CourseRepository::ids( $roles );
		if ( array() === $courses || array() === $roles ) {
			return ChangeResult::none();
		}
		$by_org = array();
		foreach ( $this->orgs_with( $courses ) as $org_id ) {
			$learners = Services::programme()->learners_with_roles( $org_id, $roles );
			if ( array() !== $learners ) {
				$by_org[ $org_id ] = $learners;
			}
		}
		Services::programme_gate()->forget();
		return Services::programme()->apply_many( $by_org, Actor::job() );
	}

	private function orgs_with( array $courses ): array {
		$courses = CourseRepository::ids( $courses );
		if ( array() === $courses ) {
			return array();
		}
		return array_map(
			'intval',
			Db::col( 'SELECT DISTINCT org_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $courses ), '%d' ) ) . ') ORDER BY org_id', array_merge( array( Db::table( 'org_catalogue' ) ), $courses ) )
		);
	}

	private function matrix_courses( int $org_id, int $role ): array {
		$org = Services::org_repo()->get( $org_id );
		return null === $org || null === $org->access_tpl_id ? array() : array_map( 'intval', array_keys( Services::access_rule_repo()->for_job_role( $org->access_tpl_id, $role ) ) );
	}

	private function courses_of( int $audience_id ): array {
		return array_map( 'intval', Db::col( 'SELECT course_id FROM %i WHERE audience_id = %d ORDER BY course_id', Db::table( 'course_audiences' ), $audience_id ) );
	}

	private function roles( array $job_role_ids ): array {
		$ids   = CourseRepository::ids( $job_role_ids );
		$known = Services::job_role_repo()->get_many( $ids );
		foreach ( $ids as $id ) {
			if ( ! isset( $known[ $id ] ) ) {
				DomainError::raise( ErrorCode::NOT_FOUND, array( 'job_role_id' => $id ) );
			}
		}
		sort( $ids );
		return $ids;
	}

	private function existing( int $id ): Audience {
		Services::audience_repo()->forget();
		$audience = Services::audience_repo()->get_many( array( $id ) )[ $id ] ?? null;
		if ( null === $audience ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $audience;
	}

	private static function write_roles( int $id, array $roles ): void {
		global $wpdb;
		if ( ! JobRoleService::hold( $roles ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => 'job_role' ) );
		}
		Db::query( 'DELETE FROM %i WHERE audience_id = %d', Db::table( 'audience_job_roles' ), $id );
		if ( array() === $roles ) {
			return;
		}
		$values = array();
		foreach ( $roles as $role ) {
			$values[] = SqlPart::of( '(%d, %d)', $id, $role );
		}
		Db::query( SqlPart::of( 'INSERT INTO %i (audience_id, job_role_id) VALUES ', Db::table( 'audience_job_roles' ) )->add( SqlPart::join( ', ', $values ) ) );
	}

	private static function name( string $name ): string {
		return mb_substr( trim( sanitize_text_field( $name ) ), 0, 190 );
	}
}
