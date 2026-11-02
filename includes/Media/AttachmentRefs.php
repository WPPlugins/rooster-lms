<?php

namespace RoosterLMS\Media;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class AttachmentRefs {

	public const SWEEP_MAX = 200;

	public static function guard( string $owner, int $attachment_id, callable $forget ): void {
		try {
			$forget( $attachment_id );
		} catch ( \Throwable $e ) {
			if ( ! $e instanceof DbError && defined( 'ROOSTER_LMS_STRICT_LOCKS' ) && ROOSTER_LMS_STRICT_LOCKS ) {
				throw $e;
			}
			error_log( 'rooster-lms: ' . $owner . ' kept deleted attachment ' . $attachment_id . ', ' . get_class( $e ) . ( $e instanceof DbError ? ' errno ' . (int) $e->errno : '' ) . '; the daily sweep forgets it' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, IDs and numbers only (P10).
		}
	}

	public static function sweep(): int {
		global $wpdb;
		$done = array();
		foreach ( self::owners() as list( $owner, $table, $column, $forget ) ) {
			$left = self::SWEEP_MAX - count( $done );
			if ( $left <= 0 ) {
				break;
			}
			$gone = array_map( 'intval', Db::col( 'SELECT DISTINCT r.%i FROM %i r LEFT JOIN %i p ON p.ID = r.%i WHERE r.%i > 0 AND p.ID IS NULL ORDER BY r.%i LIMIT %d', $column, Db::table( $table ), $wpdb->posts, $column, $column, $column, $left ) );
			foreach ( $gone as $id ) {
				self::guard( $owner, $id, $forget );
				$done[ $owner . ':' . $id ] = true;
			}
		}
		return count( $done );
	}

	private static function owners(): array {
		$persons = static fn( int $id ) => Services::persons()->forget_attachment( $id );
		return array(
			array( 'persons', 'persons', 'photo_id', $persons ),
			array( 'persons', 'person_files', 'attachment_id', $persons ),
			array( 'course files', 'course_files', 'attachment_id', static fn( int $id ) => Services::course_files()->forget_attachment( $id ) ),
			array( 'categories', 'categories', 'image_id', static fn( int $id ) => Services::categories()->forget_image( $id ) ),
		);
	}
}
