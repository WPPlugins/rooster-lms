<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Orgs\ProtectedAccounts;

defined( 'ABSPATH' ) || exit;

final class CourseStaffService {

	public const MAX_STAFF = 100;

	private array $roles_of = array();

	private array $courses_of = array();

	public function set( int $course_id, int $user_id, ?StaffRole $role, Actor $actor ): bool {
		if ( null === Users::get( $user_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $this->write(
			$course_id,
			$actor,
			static function ( array $current ) use ( $user_id, $role ): array {
				$list = array();
				$seen = false;
				foreach ( $current as $member ) {
					if ( $member[0] !== $user_id ) {
						$list[] = $member;
						continue;
					}
					$seen = true;
					if ( null !== $role ) {
						$list[] = array( $user_id, $role );
					}
				}
				if ( ! $seen && null !== $role ) {
					$list[] = array( $user_id, $role );
				}
				if ( StaffRole::PRINCIPAL === $role ) {
					$list = array_merge(
						array( array( $user_id, StaffRole::PRINCIPAL ) ),
						array_values( array_filter( $list, static fn( array $m ): bool => $m[0] !== $user_id ) )
					);
				}
				return $list;
			}
		);
	}

	public function replace( int $course_id, array $members, Actor $actor ): bool {
		$list = array();
		$seen = array();
		foreach ( $members as $member ) {
			$user_id = (int) ( $member[0] ?? 0 );
			$role    = $member[1] ?? null;
			if ( $user_id <= 0 || ! $role instanceof StaffRole || isset( $seen[ $user_id ] ) ) {
				continue;
			}
			$seen[ $user_id ] = true;
			$list[]           = array( $user_id, $role );
		}
		if ( count( $list ) > self::MAX_STAFF ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		if ( array() !== $list ) {
			$known = array_flip(
				array_map(
					'intval',
					get_users(
						array(
							'include' => array_keys( $seen ),
							'fields'  => 'ID',
						)
					)
				)
			);
			foreach ( $list as $member ) {
				if ( ! isset( $known[ $member[0] ] ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
			}
		}
		return $this->write( $course_id, $actor, static fn(): array => $list );
	}

	public function reorder( int $course_id, array $user_ids, Actor $actor ): bool {
		$user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
		return $this->write(
			$course_id,
			$actor,
			static function ( array $current ) use ( $user_ids ): array {
				$by_user = array();
				foreach ( $current as $member ) {
					$by_user[ $member[0] ] = array( $member[0], StaffRole::PRINCIPAL === $member[1] ? StaffRole::INSTRUCTOR : $member[1] );
				}
				$list = array();
				foreach ( $user_ids as $user_id ) {
					if ( isset( $by_user[ $user_id ] ) ) {
						$list[] = $by_user[ $user_id ];
						unset( $by_user[ $user_id ] );
					}
				}
				return array_merge( $list, array_values( $by_user ) );
			}
		);
	}

	public static function normal_form( array $pairs ): array {
		$teach  = array();
		$others = array();
		$seen   = array();
		foreach ( $pairs as $member ) {
			$user_id = (int) $member[0];
			if ( $user_id <= 0 || isset( $seen[ $user_id ] ) ) {
				continue;
			}
			$seen[ $user_id ] = true;
			if ( $member[1]->is_instructor() ) {
				$teach[] = array( $user_id, array() === $teach ? StaffRole::PRINCIPAL : StaffRole::INSTRUCTOR );
			} else {
				$others[] = array( $user_id, $member[1] );
			}
		}
		return array_merge( $teach, $others );
	}

	public function seed_principal( int $course_id, int $user_id ): void {
		if ( $course_id <= 0 || $user_id <= 0 || null === Users::get( $user_id ) || ! Users::can( $user_id, 'edit_rooster_courses' ) ) {
			return;
		}
		if ( null !== Db::value( 'SELECT user_id FROM %i WHERE course_id = %d LIMIT 1', Db::table( 'course_staff' ), $course_id ) ) {
			return;
		}
		Db::query( 'INSERT IGNORE INTO %i (course_id, user_id, role, position) VALUES (%d, %d, %d, 1)', Db::table( 'course_staff' ), $course_id, $user_id, StaffRole::PRINCIPAL->value );
		self::invalidate_staff_users();
		unset( $this->roles_of[ $user_id ], $this->courses_of[ $user_id ] );
	}

	public function repair( array $course_ids, bool $add_authors = false ): int {
		$course_ids = CourseRepository::ids( $course_ids );
		if ( array() === $course_ids ) {
			return 0;
		}
		global $wpdb;
		$rows  = Db::rows( 'SELECT course_id, user_id, role, position FROM %i WHERE course_id IN (' . implode( ', ', array_fill( 0, count( $course_ids ), '%d' ) ) . ') ORDER BY course_id, position, user_id', array_merge( array( Db::table( 'course_staff' ) ), $course_ids ) );
		$staff = array_fill_keys( $course_ids, array() );
		foreach ( $rows as $row ) {
			$staff[ (int) $row['course_id'] ][] = array( (int) $row['user_id'], StaffRole::tryFrom( (int) $row['role'] ) ?? StaffRole::INSTRUCTOR, (int) $row['position'] );
		}
		$authors = array();
		if ( $add_authors ) {
			foreach ( Db::rows( 'SELECT c.id, p.post_author FROM %i c JOIN %i p ON p.ID = c.home_post_id JOIN %i u ON u.ID = p.post_author WHERE c.id IN (' . implode( ', ', array_fill( 0, count( $course_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'courses' ), $wpdb->posts, $wpdb->users ), $course_ids ) ) as $row ) {
				$authors[ (int) $row['id'] ] = (int) $row['post_author'];
			}
		}
		$changed = 0;
		foreach ( $staff as $course_id => $members ) {
			$list = array_map( static fn( array $m ): array => array( $m[0], $m[1] ), $members );
			$has  = array_filter( $list, static fn( array $m ): bool => $m[1]->is_instructor() );
			if ( array() === $has && isset( $authors[ $course_id ] ) ) {
				$author = $authors[ $course_id ];
				$list   = array_merge( array( array( $author, StaffRole::PRINCIPAL ) ), array_values( array_filter( $list, static fn( array $m ): bool => $m[0] !== $author ) ) );
			}
			$before = array();
			foreach ( $members as $m ) {
				$before[ $m[0] ] = array( $m[1], $m[2] );
			}
			if ( $this->store( $course_id, $before, self::normal_form( $list ) ) ) {
				++$changed;
			}
		}
		$this->roles_of   = array();
		$this->courses_of = array();
		self::invalidate_staff_users();
		return $changed;
	}

	public function for_course( int $course_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT user_id, role FROM %i WHERE course_id = %d ORDER BY position, user_id', Db::table( 'course_staff' ), $course_id ) as $row ) {
			$out[ (int) $row['user_id'] ] = StaffRole::tryFrom( (int) $row['role'] ) ?? StaffRole::INSTRUCTOR;
		}
		return $out;
	}

	public function principal( int $course_id ): int {
		return (int) Db::value( 'SELECT user_id FROM %i WHERE course_id = %d AND role = %d ORDER BY position, user_id LIMIT 1', Db::table( 'course_staff' ), $course_id, StaffRole::PRINCIPAL->value );
	}

	public function instructors( array $course_ids, bool $principal_only = false ): array {
		$course_ids = CourseRepository::ids( $course_ids );
		if ( array() === $course_ids ) {
			return array();
		}
		$roles = $principal_only ? array( StaffRole::PRINCIPAL->value ) : array( StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value );
		$rows  = Db::rows(

				'SELECT course_id, user_id FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $course_ids ), '%d' ) ) . ') AND role IN (' . implode( ',', array_fill( 0, count( $roles ), '%d' ) ) . ') ORDER BY course_id, position, user_id',
				array_merge( array( Db::table( 'course_staff' ) ), $course_ids, $roles )

		);
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['course_id'] ][] = (int) $row['user_id'];
		}
		return $out;
	}

	public function course_ids_of( int $user_id ): array {
		if ( isset( $this->courses_of[ $user_id ] ) ) {
			return $this->courses_of[ $user_id ];
		}
		return array_keys( $this->roles( $user_id ) );
	}

	public function instructed_course_ids( int $user_id ): array {
		$roles = array( StaffRole::PRINCIPAL->value, StaffRole::INSTRUCTOR->value );
		return array_keys( array_filter( $this->roles( $user_id ), static fn( int $role ): bool => in_array( $role, $roles, true ) ) );
	}

	public function role_of( int $user_id, int $course_id ): ?StaffRole {
		$role = $this->roles( $user_id )[ $course_id ] ?? null;
		return null === $role ? null : StaffRole::tryFrom( $role );
	}

	public function forget(): void {
		$this->roles_of    = array();
		$this->courses_of  = array();
		self::$staff_users = null;
	}

	public const STAFF_USERS_OPTION = 'rooster_lms_staff_users';

	private static ?array $staff_users = null;

	public static function staff_users(): array {
		if ( null !== self::$staff_users ) {
			return self::$staff_users;
		}
		$stored = get_option( self::STAFF_USERS_OPTION, null );
		if ( ! is_array( $stored ) ) {
			try {
				$stored = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i', Db::table( 'course_staff' ) ) );
			} catch ( \RoosterLMS\Data\DbError $e ) {
				unset( $e );
				return array();
			}
			update_option( self::STAFF_USERS_OPTION, $stored, true );
		}
		self::$staff_users = array_fill_keys( array_map( 'intval', $stored ), true );
		return self::$staff_users;
	}

	public static function invalidate_staff_users(): void {
		$ids               = array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i', Db::table( 'course_staff' ) ) );
		self::$staff_users = array_fill_keys( $ids, true );
		update_option( self::STAFF_USERS_OPTION, $ids, true );
	}

	private function roles( int $user_id ): array {
		if ( $user_id <= 0 || ! isset( self::staff_users()[ $user_id ] ) ) {
			return array();
		}
		if ( ! isset( $this->roles_of[ $user_id ] ) ) {
			$roles = array();
			foreach ( Db::rows( 'SELECT course_id, role FROM %i WHERE user_id = %d ORDER BY course_id', Db::table( 'course_staff' ), $user_id ) as $row ) {
				$roles[ (int) $row['course_id'] ] = (int) $row['role'];
			}
			$this->roles_of[ $user_id ] = $roles;
		}
		return $this->roles_of[ $user_id ];
	}

	private function write( int $course_id, Actor $actor, callable $change ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		self::authorize( $actor, $course_id );
		$result = Transaction::run(
			function () use ( $course_id, $actor, $change ): array {
			if ( null === Db::row( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id ) ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$before  = array();
				$current = array();
				foreach ( Db::rows( 'SELECT user_id, role, position FROM %i WHERE course_id = %d ORDER BY position, user_id FOR UPDATE', Db::table( 'course_staff' ), $course_id ) as $row ) {
					$role                            = StaffRole::tryFrom( (int) $row['role'] ) ?? StaffRole::INSTRUCTOR;
					$before[ (int) $row['user_id'] ] = array( $role, (int) $row['position'] );
					$current[]                       = array( (int) $row['user_id'], $role );
				}
				$after = self::normal_form( $change( $current ) );
				if ( count( $after ) > self::MAX_STAFF ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
				}
				if ( ! $actor->is_trusted() && ! $actor->is_site_admin() ) {
					foreach ( $after as $member ) {
						if ( ! isset( $before[ $member[0] ] ) && ProtectedAccounts::is_protected( $member[0] ) ) {
							DomainError::raise( ErrorCode::PROTECTED_ACCOUNT );
						}
					}
				}
				if ( ! $this->store( $course_id, $before, $after ) ) {
					return array( false, array() );
				}
				$writer = new EventWriter();
				$roles  = array();
				foreach ( $after as $member ) {
					$roles[ $member[0] ] = $member[1];
				}
				foreach ( $before as $user_id => $old ) {
					if ( ! isset( $roles[ $user_id ] ) ) {
						$writer->record( new Event( Verb::CURRICULUM_CHANGED, $actor, $user_id, $course_id, 0, 0, 0, 0.0 ) );
					}
				}
				foreach ( $roles as $user_id => $role ) {
					if ( ( $before[ $user_id ][0] ?? null ) !== $role ) {
						$writer->record( new Event( Verb::CURRICULUM_CHANGED, $actor, $user_id, $course_id, 0, 0, 0, (float) $role->value ) );
					}
				}
				return array( true, array_values( array_unique( array_merge( array_keys( $before ), array_keys( $roles ) ) ) ) );
			}
		);
		if ( ! $result[0] ) {
			return false;
		}
		foreach ( $result[1] as $user_id ) {
			unset( $this->roles_of[ $user_id ], $this->courses_of[ $user_id ] );
		}
		self::invalidate_staff_users();
		Transaction::after_commit(
			static function () use ( $course_id ): void {
				do_action( 'rooster_lms_course_staff_changed', $course_id );
			}
		);
		return true;
	}

	private function store( int $course_id, array $before, array $after ): bool {
		global $wpdb;
		$table   = Db::table( 'course_staff' );
		$keep    = array();
		$upserts = array();
		foreach ( $after as $index => $member ) {
			$keep[ $member[0] ] = true;
			$position           = $index + 1;
			$old                = $before[ $member[0] ] ?? null;
			if ( null === $old || $old[0] !== $member[1] || $old[1] !== $position ) {
				$upserts[] = SqlPart::of( '(%d, %d, %d, %d)', $course_id, $member[0], $member[1]->value, $position );
			}
		}
		$gone = array_values( array_diff( array_keys( $before ), array_keys( $keep ) ) );
		if ( array() !== $gone ) {
			Db::query( 'DELETE FROM %i WHERE course_id = %d AND user_id IN (' . implode( ',', array_fill( 0, count( $gone ), '%d' ) ) . ')', array_merge( array( $table, $course_id ), $gone ) );
		}
		if ( array() !== $upserts ) {
			Db::query( SqlPart::of( 'INSERT INTO %i (course_id, user_id, role, position) VALUES ', $table )->add( SqlPart::join( ', ', $upserts ) )->add( ' ON DUPLICATE KEY UPDATE role = VALUES(role), position = VALUES(position)' ) );
		}
		return array() !== $gone || array() !== $upserts;
	}

	private static function authorize( Actor $actor, int $course_id ): void {
		if ( $actor->is_trusted() ) {
			return;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 || ! Users::can( $actor->user_id, 'rooster_lms_manage_course_staff', $course_id ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
	}

	public function prime( int $user_id, array $course_ids, ?array $roles = null ): void {
		$ids    = array_values( array_map( 'intval', $course_ids ) );
		$joined = null === $roles ? implode( ',', $ids ) : implode( ',', array_map( static fn( $course, $role ): string => (int) $course . ':' . (int) $role, array_keys( $roles ), $roles ) );
		if ( $user_id <= 0 || strlen( $joined ) >= self::PRIME_MAX_BYTES ) {
			return;
		}
		$this->courses_of[ $user_id ] = $ids;
		if ( null !== $roles && ! isset( $this->roles_of[ $user_id ] ) ) {
			$map = array();
			foreach ( $roles as $course => $role ) {
				$map[ (int) $course ] = (int) $role;
			}
			ksort( $map );
			$this->roles_of[ $user_id ] = $map;
		}
	}

	public const PRIME_MAX_BYTES = 1000;
}
