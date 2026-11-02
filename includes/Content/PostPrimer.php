<?php

namespace RoosterLMS\Content;

use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PostPrimer {

	public static int $misses = 0;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'the_posts', array( $this, 'prime' ), 10, 1 );
	}

	public function prime( $posts ) {
		if ( ! is_array( $posts ) || array() === $posts ) {
			return $posts;
		}
		$units   = array();
		$courses = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( PostTypes::LESSON === $post->post_type || PostTypes::QUIZ === $post->post_type ) {
				$units[] = (int) $post->ID;
			} elseif ( PostTypes::COURSE === $post->post_type ) {
				$courses[] = (int) $post->ID;
			}
		}
		if ( array() !== $courses ) {
			Services::course_repo()->ids_for_posts( $courses );
		}
		if ( array() !== $units ) {
			self::prime_units( $units );
		}
		return $posts;
	}

	private const CACHED_LIMIT = 200;

	public static function prime_cached_units( int $post_id ): void {
		$repo = Services::unit_repo();
		if ( $repo->knows_post( $post_id ) ) {
			return;
		}
		$ids = array( $post_id );
		foreach ( self::cached_posts() as $post ) {
			if ( count( $ids ) >= self::CACHED_LIMIT ) {
				break;
			}
			if ( is_object( $post ) && isset( $post->ID, $post->post_type ) && in_array( $post->post_type, array( PostTypes::LESSON, PostTypes::QUIZ ), true ) && ! $repo->knows_post( (int) $post->ID ) ) {
				$ids[] = (int) $post->ID;
			}
		}
		self::prime_units( array_values( array_unique( $ids ) ) );
	}

	private static function cached_posts(): array {
		global $wp_object_cache;
		try {
			if ( is_object( $wp_object_cache ) && isset( $wp_object_cache->cache ) && is_array( $wp_object_cache->cache ) ) {
				$group = $wp_object_cache->cache['posts'] ?? array();
				return is_array( $group ) ? $group : array();
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return array();
	}

	public static function prime_units( array $post_ids ): void {
		$unit_ids = Services::unit_repo()->ids_for_posts( $post_ids );
		$langs    = Services::unit_repo()->langs_for_posts( $post_ids );
		if ( array() === $unit_ids ) {
			return;
		}
		$placements = Services::curriculum_repo()->placements_for_units( array_values( $unit_ids ) );
		$by_lang    = array();
		foreach ( $unit_ids as $post_id => $unit_id ) {
			foreach ( $placements[ $unit_id ] ?? array() as $item ) {
				$by_lang[ $langs[ $post_id ] ?? '' ][] = $item->course_id;
			}
		}
		foreach ( $by_lang as $lang => $course_ids ) {
			Services::posts()->for_objects( ObjectType::COURSE, array_values( array_unique( $course_ids ) ), (string) $lang );
		}
		Services::gate()->prime_posts( get_current_user_id(), $post_ids );
	}
}
