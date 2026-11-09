<?php

namespace RoosterLMS\Admin\Courses;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CourseStatus {

	public const OPS = array( 'trash', 'untrash', 'delete', 'archive', 'unarchive' );

	public static function posts( int $course_id ): array {
		$course = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$ids  = array_map( 'intval', Db::col( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id', Db::table( 'object_posts' ), ObjectType::COURSE->value, $course_id ) );
		$home = (int) $course->home_post_id;
		$ids  = array_values( array_diff( $ids, array( $home ) ) );
		if ( $home > 0 && null !== get_post( $home ) ) {
			$ids[] = $home;
		}
		if ( array() === $ids ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $ids;
	}

	public static function apply( int $course_id, string $op ): int {
		if ( ! in_array( $op, self::OPS, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'op' ) );
		}
		if ( 'archive' === $op || 'unarchive' === $op ) {
			foreach ( self::posts( $course_id ) as $post_id ) {
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
			}
			return Services::courses()->set_archived( ObjectType::COURSE, $course_id, 'archive' === $op ) ? 1 : 0;
		}
		$posts = array_values(
			array_filter(
				self::posts( $course_id ),
				static function ( int $post_id ) use ( $op ): bool {
					$trashed = 'trash' === get_post_status( $post_id );
					return 'delete' === $op || ( 'trash' === $op ? ! $trashed : $trashed );
				}
			)
		);
		foreach ( $posts as $post_id ) {
			if ( ! current_user_can( 'delete_post', $post_id ) ) {
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
		}
		$done = 0;
		if ( 'untrash' === $op ) {
			add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		}
		try {
			foreach ( $posts as $post_id ) {
				$result = match ( $op ) {
					'trash' => wp_trash_post( $post_id ),
					'untrash' => wp_untrash_post( $post_id ),
					default => wp_delete_post( $post_id, true ),
				};
				$done += empty( $result ) ? 0 : 1;
			}
		} finally {
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		}
		Services::course_repo()->forget( array( $course_id ) );
		return $done;
	}
}
