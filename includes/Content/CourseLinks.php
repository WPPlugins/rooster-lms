<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class CourseLinks {

	public const MAX_EDITIONS = 200;

	public function link( int $course_id, int $linked_id, LinkKind $kind, Actor $actor ): bool {
		$this->authorize( $course_id, $actor );
		if ( $linked_id === $course_id || null === Services::course_repo()->get( $linked_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'linked_course' ) );
		}
		$this->authorize_other( $linked_id, $actor );
		return (bool) Transaction::run(
			static function () use ( $course_id, $linked_id, $kind, $actor ): bool {
			$rows = Db::rows( 'SELECT linked_id, kind, sort FROM %i WHERE course_id = %d ORDER BY sort, linked_id FOR UPDATE', Db::table( 'course_links' ), $course_id );
				$sort = 0;
				foreach ( $rows as $row ) {
					if ( (int) $row['linked_id'] === $linked_id ) {
						if ( (int) $row['kind'] === $kind->value ) {
							return false;
						}
						Db::query( 'UPDATE %i SET kind = %d WHERE course_id = %d AND linked_id = %d', Db::table( 'course_links' ), $kind->value, $course_id, $linked_id );
						( new EventWriter() )->record( new Event( Verb::COURSE_SETTINGS_CHANGED, $actor, 0, $course_id, 0, 0, 0, (float) $kind->value, $linked_id ) );
						return true;
					}
					$sort = max( $sort, (int) $row['sort'] + 1 );
				}
				Db::query( 'INSERT INTO %i (course_id, linked_id, kind, sort) VALUES (%d, %d, %d, %d)', Db::table( 'course_links' ), $course_id, $linked_id, $kind->value, $sort );
				( new EventWriter() )->record( new Event( Verb::COURSE_SETTINGS_CHANGED, $actor, 0, $course_id, 0, 0, 0, (float) $kind->value, $linked_id ) );
				return true;
			}
		);
	}

	public function unlink( int $course_id, int $linked_id, Actor $actor ): bool {
		$this->authorize( $course_id, $actor );
		return (bool) Transaction::run(
			static function () use ( $course_id, $linked_id, $actor ): bool {
			if ( null === Db::row( 'SELECT kind FROM %i WHERE course_id = %d AND linked_id = %d FOR UPDATE', Db::table( 'course_links' ), $course_id, $linked_id ) ) {
					return false;
				}
				Db::query( 'DELETE FROM %i WHERE course_id = %d AND linked_id = %d', Db::table( 'course_links' ), $course_id, $linked_id );
				( new EventWriter() )->record( new Event( Verb::COURSE_SETTINGS_CHANGED, $actor, 0, $course_id, 0, 0, 0, 0.0, $linked_id ) );
				return true;
			}
		);
	}

	public function links( int $course_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT linked_id, kind FROM %i WHERE course_id = %d ORDER BY sort, linked_id', Db::table( 'course_links' ), $course_id ) as $row ) {
			$out[] = array(
				'linked_id' => (int) $row['linked_id'],
				'kind'      => LinkKind::tryFrom( (int) $row['kind'] ) ?? LinkKind::RELATED,
			);
		}
		return $out;
	}

	public function linked_from( int $course_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT course_id, kind FROM %i WHERE linked_id = %d ORDER BY course_id', Db::table( 'course_links' ), $course_id ) as $row ) {
			$out[] = array(
				'course_id' => (int) $row['course_id'],
				'kind'      => LinkKind::tryFrom( (int) $row['kind'] ) ?? LinkKind::RELATED,
			);
		}
		return $out;
	}

	public function set_edition_of( int $course_id, int $previous_id, Actor $actor ): void {
		$this->authorize( $course_id, $actor );
		if ( $previous_id < 0 || $previous_id === $course_id || ( $previous_id > 0 && null === Services::course_repo()->get( $previous_id ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'edition' ) );
		}
		if ( $previous_id > 0 && in_array( $course_id, $this->earlier_editions( $previous_id ), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'edition' ) );
		}
		if ( $previous_id > 0 ) {
			$this->authorize_other( $previous_id, $actor );
		}
		Transaction::run(
			static function () use ( $course_id, $previous_id, $actor ): void {
			$old = Db::value( 'SELECT edition_of FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id );
				if ( (int) $old === $previous_id ) {
					return;
				}
				if ( $previous_id > 0 ) {
					Db::query( 'UPDATE %i SET edition_of = %d, updated_at = %s WHERE id = %d', Db::table( 'courses' ), $previous_id, Transaction::now(), $course_id );
				} else {
					Db::query( 'UPDATE %i SET edition_of = NULL, updated_at = %s WHERE id = %d', Db::table( 'courses' ), Transaction::now(), $course_id );
				}
				( new EventWriter() )->record( new Event( Verb::COURSE_SETTINGS_CHANGED, $actor, 0, $course_id, 0, 0, 0, null, $previous_id ) );
			}
		);
		Services::course_repo()->forget( array( $course_id ) );
	}

	public function earlier_editions( int $course_id ): array {
		$out  = array();
		$seen = array( $course_id => true );
		$next = Services::course_repo()->get( $course_id )?->edition_of ?? 0;
		$n    = 0;
		while ( $next > 0 && ! isset( $seen[ $next ] ) && $n < self::MAX_EDITIONS ) {
			++$n;
			$out[]         = $next;
			$seen[ $next ] = true;
			$next          = Services::course_repo()->get( $next )?->edition_of ?? 0;
		}
		return $out;
	}

	public function later_editions( int $course_id ): array {
		$out  = array();
		$seen = array( $course_id => true );
		$from = array( $course_id );
		$n    = 0;
		while ( array() !== $from && $n < self::MAX_EDITIONS ) {
			++$n;
			$ids  = array_map( 'intval', Db::col( 'SELECT id FROM %i WHERE edition_of IN (' . implode( ',', array_fill( 0, count( $from ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'courses' ) ), $from ) ) );
			$from = array();
			foreach ( $ids as $id ) {
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$out[]       = $id;
					$from[]      = $id;
				}
			}
		}
		return $out;
	}

	public function earlier_courses( int $course_id ): array {
		$ids = $this->earlier_editions( $course_id );
		foreach ( $this->linked_from( $course_id ) as $link ) {
			$ids[] = $link['course_id'];
		}
		foreach ( $this->links( $course_id ) as $link ) {
			if ( LinkKind::RELATED === $link['kind'] ) {
				$ids[] = $link['linked_id'];
			}
		}
		$ids = array_values( array_diff( array_unique( $ids ), array( $course_id ) ) );
		sort( $ids );
		return $ids;
	}

	private function authorize( int $course_id, Actor $actor ): void {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
	}

	public static function may_link_to( int $course_id, Actor $actor ): bool {
		if ( $actor->is_trusted() ) {
			return true;
		}
		if ( $actor->is_learner() || $actor->user_id <= 0 ) {
			return false;
		}
		if ( $actor->is_site_admin() ) {
			return true;
		}
		$course = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		return null !== $course && $course->home_post_id > 0 && Users::can( $actor->user_id, 'edit_post', $course->home_post_id );
	}

	private function authorize_other( int $course_id, Actor $actor ): void {
		if ( ! self::may_link_to( $course_id, $actor ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'linked_course' ) );
		}
	}
}
