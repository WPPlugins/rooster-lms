<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class GrantScope {

	public const WHOLE_SOURCES = 0xFFFF & ~( 32 | 512 );

	private array $memo = array();

	private array $hidden = array();

	public static function in_use(): bool {
		return true === Settings::get( 'scope_in_use' );
	}

	public static function opens_whole( int $sources ): bool {
		return 0 !== ( $sources & self::WHOLE_SOURCES );
	}

	public function widen( GrantResult $result, ScopeKind $kind, array $ids, Actor $actor ): bool {
		Authorize::site_admin( $actor );
		$ids = CourseRepository::ids( $ids );
		if ( $result->grant_id <= 0 || array() === $ids ) {
			return false;
		}
		$changed = (bool) Transaction::run(
			function () use ( $result, $kind, $ids ): bool {
			$grant = Db::row( 'SELECT id, user_id, course_id, revoked_at FROM %i WHERE id = %d FOR UPDATE', Db::table( 'grants' ), $result->grant_id );
				if ( null === $grant ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				self::check_ids( (int) $grant['course_id'], $kind, $ids );
				$fresh = GrantOutcome::CREATED === $result->outcome || GrantOutcome::REACTIVATED === $result->outcome || 0 !== ( $result->added & GrantSource::PURCHASE->value );
				if ( $fresh ) {
					Db::query( 'DELETE FROM %i WHERE grant_id = %d', Db::table( 'grant_scope' ), $result->grant_id );
				} elseif ( null === Db::value( 'SELECT grant_id FROM %i WHERE grant_id = %d LIMIT 1 FOR UPDATE', Db::table( 'grant_scope' ), $result->grant_id ) ) {
					return false;
				}
				self::insert( $result->grant_id, $kind, $ids );
				$this->forget( (int) $grant['user_id'] );
				return true;
			}
		);
		return $changed;
	}

	public function replace( int $grant_id, array $sections, array $items, Actor $actor ): void {
		Authorize::site_admin( $actor );
		$sections = CourseRepository::ids( $sections );
		$items    = CourseRepository::ids( $items );
		Transaction::run(
			function () use ( $grant_id, $sections, $items ): void {
			$grant = Db::row( 'SELECT user_id, course_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'grants' ), $grant_id );
				if ( null === $grant ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( array() !== $sections ) {
					self::check_ids( (int) $grant['course_id'], ScopeKind::SECTION, $sections );
				}
				if ( array() !== $items ) {
					self::check_ids( (int) $grant['course_id'], ScopeKind::ITEM, $items );
				}
				if ( self::in_use() ) {
					Db::query( 'DELETE FROM %i WHERE grant_id = %d', Db::table( 'grant_scope' ), $grant_id );
				}
				if ( array() !== $sections ) {
					self::insert( $grant_id, ScopeKind::SECTION, $sections );
				}
				if ( array() !== $items ) {
					self::insert( $grant_id, ScopeKind::ITEM, $items );
				}
				$this->forget( (int) $grant['user_id'] );
			}
		);
	}

	public function remove( int $grant_id, ScopeKind $kind, array $ids, Actor $actor ): int {
		Authorize::site_admin( $actor );
		$ids = CourseRepository::ids( $ids );
		if ( $grant_id <= 0 || array() === $ids ) {
			return 0;
		}
		return (int) Transaction::run(
			function () use ( $grant_id, $kind, $ids ): int {
			$user = Db::value( 'SELECT user_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'grants' ), $grant_id );
				$n    = Db::query( 'DELETE FROM %i WHERE grant_id = %d AND kind = %d AND scope_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'grant_scope' ), $grant_id, $kind->value ), $ids ) );
				$this->forget( null === $user ? null : (int) $user );
				return $n;
			}
		);
	}

	public function clear( int $grant_id, Actor $actor ): int {
		Authorize::site_admin( $actor );
		if ( $grant_id <= 0 || ! self::in_use() ) {
			return 0;
		}
		return (int) Transaction::run(
			function () use ( $grant_id ): int {
			$n = Db::query( 'DELETE FROM %i WHERE grant_id = %d', Db::table( 'grant_scope' ), $grant_id );
				$this->forget();
				return $n;
			}
		);
	}

	public function purchase_removed( array $grant_ids ): void {
		if ( array() === $grant_ids || ! self::in_use() ) {
			return;
		}
		$grant_ids = CourseRepository::ids( $grant_ids );
		if ( array() === $grant_ids ) {
			return;
		}
		Db::query( 'DELETE FROM %i WHERE grant_id IN (' . implode( ',', array_fill( 0, count( $grant_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'grant_scope' ) ), $grant_ids ) );
		$this->forget();
	}

	public function of_grant( int $grant_id ): array {
		$out = array(
			'sections' => array(),
			'items'    => array(),
		);
		if ( $grant_id <= 0 || ! self::in_use() ) {
			return $out;
		}
		foreach ( Db::rows( 'SELECT /* outside-tx */ kind, scope_id FROM %i WHERE grant_id = %d ORDER BY kind, scope_id', Db::table( 'grant_scope' ), $grant_id ) as $row ) {
			$out[ ScopeKind::SECTION->value === (int) $row['kind'] ? 'sections' : 'items' ][] = (int) $row['scope_id'];
		}
		return $out;
	}

	public function for_learner( int $user_id, int $course_id ): ?array {
		if ( $user_id <= 0 || $course_id <= 0 || ! self::in_use() ) {
			return null;
		}
		$key = $user_id . ':' . $course_id;
		if ( ! array_key_exists( $key, $this->memo ) ) {
			$this->prime( $user_id, array( $course_id ) );
		}
		return $this->memo[ $key ] ?? null;
	}

	public function prime( int $user_id, array $course_ids ): void {
		if ( $user_id <= 0 || ! self::in_use() ) {
			return;
		}
		$miss = array();
		foreach ( CourseRepository::ids( $course_ids ) as $course_id ) {
			if ( ! array_key_exists( $user_id . ':' . $course_id, $this->memo ) ) {
				$miss[] = $course_id;
			}
		}
		if ( array() === $miss ) {
			return;
		}
		$rows   = Db::rows(

				'SELECT /* outside-tx */ g.id, g.course_id, g.sources, s.kind, s.scope_id FROM %i g LEFT JOIN %i s ON s.grant_id = g.id WHERE g.user_id = %d AND g.course_id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') AND g.revoked_at IS NULL ORDER BY g.course_id, g.id',
				array_merge( array( Db::table( 'grants' ), Db::table( 'grant_scope' ), $user_id ), $miss )

		);
		$scopes = array();
		$whole  = array();
		foreach ( $rows as $row ) {
			$course_id = (int) $row['course_id'];
			if ( null === $row['kind'] || self::opens_whole( (int) $row['sources'] ) ) {
				$whole[ $course_id ] = true;
				continue;
			}
			$scopes[ $course_id ][ ScopeKind::SECTION->value === (int) $row['kind'] ? 'sections' : 'items' ][] = (int) $row['scope_id'];
		}
		foreach ( $miss as $course_id ) {
			$key = $user_id . ':' . $course_id;
			if ( isset( $whole[ $course_id ] ) || ! isset( $scopes[ $course_id ] ) ) {
				$this->memo[ $key ] = null;
				continue;
			}
			$this->memo[ $key ] = array(
				'sections' => array_values( array_unique( $scopes[ $course_id ]['sections'] ?? array() ) ),
				'items'    => array_values( array_unique( $scopes[ $course_id ]['items'] ?? array() ) ),
			);
		}
	}

	public function hidden_items( int $user_id, int $course_id ): array {
		$scope = $this->for_learner( $user_id, $course_id );
		if ( null === $scope ) {
			return array();
		}
		$key = $user_id . ':' . $course_id;
		if ( ! isset( $this->hidden[ $key ] ) ) {
			$sections = array_flip( $scope['sections'] );
			$items    = array_flip( $scope['items'] );
			$out      = array();
			foreach ( Services::curriculum_repo()->outline( $course_id )->items as $item ) {
				if ( ! isset( $items[ $item->id ] ) && ( null === $item->section_id || ! isset( $sections[ $item->section_id ] ) ) ) {
					$out[] = $item->id;
				}
			}
			sort( $out );
			$this->hidden[ $key ] = $out;
		}
		return $this->hidden[ $key ];
	}

	public function forget( ?int $user_id = null ): void {
		if ( null === $user_id ) {
			$this->memo   = array();
			$this->hidden = array();
			return;
		}
		foreach ( array( 'memo', 'hidden' ) as $property ) {
			foreach ( array_keys( $this->{$property} ) as $key ) {
				if ( str_starts_with( $key, $user_id . ':' ) ) {
					unset( $this->{$property}[ $key ] );
				}
			}
		}
	}

	private static function check_ids( int $course_id, ScopeKind $kind, array $ids ): void {
		$table = ScopeKind::SECTION === $kind ? 'sections' : 'items';
		$found = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') LOCK IN SHARE MODE', array_merge( array( Db::table( $table ), $course_id ), $ids ) );
		if ( count( $ids ) !== $found ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'scope' ) );
		}
	}

	private static function insert( int $grant_id, ScopeKind $kind, array $ids ): void {
		global $wpdb;
		$values = array();
		foreach ( $ids as $id ) {
			$values[] = SqlPart::of( '(%d, %d, %d)', $grant_id, $kind->value, $id );
		}
		Db::query( SqlPart::of( 'INSERT IGNORE INTO %i (grant_id, kind, scope_id) VALUES ', Db::table( 'grant_scope' ) )->add( SqlPart::join( ', ', $values ) ) );
		if ( ! self::in_use() ) {
			Settings::update( array( 'scope_in_use' => true ) );
		}
	}
}
