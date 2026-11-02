<?php

namespace RoosterLMS\Community;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Wishlist {

	public const MAX = 500;

	public function add( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( ! CourseFacts::exists( $course_id ) || ! Services::gate()->can_view_course( $user_id, $course_id )->allowed ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $this->count( $user_id ) >= self::MAX && ! $this->has( $user_id, $course_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'full' ) );
		}
		$this->put( $user_id, $course_id );
		return true;
	}

	public function put( int $user_id, int $course_id, ?string $at = null ): bool {
		return (bool) Transaction::run(
			static function () use ( $user_id, $course_id, $at ): bool {
			return Db::query( 'INSERT IGNORE INTO %i (user_id, course_id, created_at) VALUES (%d, %d, %s)', Db::table( 'wishlists' ), $user_id, $course_id, $at ?? Transaction::now() ) > 0;
			}
		);
	}

	public function remove( int $user_id, int $course_id ): bool {
		return $user_id > 0 && Db::query( 'DELETE FROM %i WHERE user_id = %d AND course_id = %d', Db::table( 'wishlists' ), $user_id, $course_id ) > 0;
	}

	public function has( int $user_id, int $course_id ): bool {
		return $user_id > 0 && null !== Db::value( 'SELECT 1 FROM %i WHERE user_id = %d AND course_id = %d', Db::table( 'wishlists' ), $user_id, $course_id );
	}

	public function count( int $user_id ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', Db::table( 'wishlists' ), $user_id );
	}

	public function list( int $user_id, int $page = 1, int $per_page = 50 ): array {
		$per_page = max( 1, min( 100, $per_page ) );
		$rows     = $user_id > 0 ? Db::rows( 'SELECT course_id, created_at FROM %i WHERE user_id = %d ORDER BY created_at DESC, course_id DESC LIMIT %d', Db::table( 'wishlists' ), $user_id, self::MAX ) : array();
		$ids      = array_map( static fn( array $r ): int => (int) $r['course_id'], $rows );
		Services::course_repo()->get_many( $ids );
		$items = array();
		foreach ( $rows as $r ) {
			if ( Services::gate()->can_view_course( $user_id, (int) $r['course_id'] )->allowed ) {
				$items[] = array(
					'course_id'  => (int) $r['course_id'],
					'created_at' => (string) $r['created_at'],
				);
			}
		}
		return array(
			'items' => array_slice( $items, ( max( 1, $page ) - 1 ) * $per_page, $per_page ),
			'total' => count( $items ),
		);
	}

	public function delete_course( int $course_id ): int {
		return $course_id > 0 ? Db::query( 'DELETE FROM %i WHERE course_id = %d', Db::table( 'wishlists' ), $course_id ) : 0;
	}
}
