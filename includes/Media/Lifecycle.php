<?php

namespace RoosterLMS\Media;

use RoosterLMS\Content\CourseService;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Privacy\UserTable;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	private static array $pending = array();

	public static function before_delete( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post ) {
			$post = get_post( (int) $post_id );
		}
		if ( ! $post instanceof \WP_Post || null === CourseService::type_of( $post ) ) {
			return;
		}
		$row = Db::row( 'SELECT object_type, object_id FROM %i WHERE post_id = %d', Db::table( 'object_posts' ), (int) $post->ID );
		if ( null !== $row ) {
			self::$pending[ (int) $post->ID ] = array( (int) $row['object_type'], (int) $row['object_id'] );
		}
	}

	public static function deleted( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( self::$pending[ $post_id ] ) ) {
			return;
		}
		list( $type, $object_id ) = self::$pending[ $post_id ];
		unset( self::$pending[ $post_id ] );
		$left = Db::value( 'SELECT post_id FROM %i WHERE object_type = %d AND object_id = %d LIMIT 1', Db::table( 'object_posts' ), $type, $object_id );
		if ( null !== $left ) {
			return;
		}
		$owner = ObjectType::COURSE->value === $type ? MediaOwner::COURSE : MediaOwner::UNIT;
		Services::media()->purge_owners( $owner, array( $object_id ) );
	}

	public static function registry( $tables ) {
		if ( ! is_array( $tables ) ) {
			return $tables;
		}
		$entry = new UserTable(
			'media_progress',
			'user_id',
			'media-progress',
			__( 'Rooster LMS: video, audio and PDF progress', 'rooster-lms' ),
			array(
				'item_id'        => __( 'Curriculum item', 'rooster-lms' ),
				'cycle'          => __( 'Cycle', 'rooster-lms' ),
				'media_id'       => __( 'Media', 'rooster-lms' ),
				'position_sec'   => __( 'Position (seconds)', 'rooster-lms' ),
				'max_percent'    => __( 'Highest percent reached', 'rooster-lms' ),
				'seconds_played' => __( 'Seconds played', 'rooster-lms' ),
				'pages_seen'     => __( 'Pages seen', 'rooster-lms' ),
				'updated_at'     => __( 'Last update', 'rooster-lms' ),
			),
			'item_id,cycle'
		);
		$last  = end( $tables );
		if ( $last instanceof UserTable && 'people' === $last->table ) {
			array_splice( $tables, count( $tables ) - 1, 0, array( $entry ) );
			return $tables;
		}
		$tables[] = $entry;
		return $tables;
	}
}
