<?php

namespace RoosterLMS\Admin\Lessons;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class LessonStatus {

	public const STATUSES = array( 'publish', 'draft' );

	public static function posts( int $unit_id ): array {
		$ids = array_map( 'intval', Db::col( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d ORDER BY post_id', Db::table( 'object_posts' ), ObjectType::UNIT->value, $unit_id ) );
		if ( array() === $ids ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		return $ids;
	}

	private static function authorise( array $posts, string $cap ): void {
		foreach ( $posts as $post_id ) {
			if ( ! current_user_can( $cap, $post_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- edit_post, publish_post or delete_post.
				DomainError::raise( ErrorCode::FORBIDDEN );
			}
		}
	}

	public static function set( int $unit_id, string $status ): int {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'status' ) );
		}
		$posts = array_values( array_filter( self::posts( $unit_id ), static fn( int $id ): bool => 'trash' !== get_post_status( $id ) ) );
		self::authorise( $posts, 'edit_post' );
		if ( 'publish' === $status ) {
			self::authorise( $posts, 'publish_post' );
		}
		$changed = 0;
		foreach ( $posts as $post_id ) {
			if ( get_post_status( $post_id ) === $status ) {
				continue;
			}
			$result = wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => $status,
				),
				true
			);
			if ( ! is_wp_error( $result ) ) {
				++$changed;
			}
		}
		return $changed;
	}

	public static function trash( int $unit_id ): void {
		$posts = self::posts( $unit_id );
		self::authorise( $posts, 'delete_post' );
		foreach ( $posts as $post_id ) {
			if ( 'trash' !== get_post_status( $post_id ) ) {
				wp_trash_post( $post_id );
			}
		}
	}

	public static function restore( int $unit_id ): void {
		$posts = self::posts( $unit_id );
		self::authorise( $posts, 'delete_post' );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		try {
			foreach ( $posts as $post_id ) {
				if ( 'trash' === get_post_status( $post_id ) ) {
					wp_untrash_post( $post_id );
				}
			}
		} finally {
			remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
		}
	}

	public static function archive( int $unit_id, bool $archived ): bool {
		self::authorise( self::posts( $unit_id ), 'edit_post' );
		return \RoosterLMS\Domain\Services::courses()->set_archived( ObjectType::UNIT, $unit_id, $archived );
	}
}
