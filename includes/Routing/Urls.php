<?php

namespace RoosterLMS\Routing;

use RoosterLMS\Blocks\Learner;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class Urls {

	private static array $memo = array();

	public static function course_url( int $course_id, string $lang = '' ): string {
		$lang = '' !== $lang ? $lang : Switcher::current();
		$key  = $course_id . ':0:' . $lang;
		if ( ! isset( self::$memo[ $key ] ) ) {
			$post_id            = self::course_post( $course_id, $lang );
			self::$memo[ $key ] = $post_id > 0 ? Services::posts()->permalink( $post_id ) : '';
		}
		return self::$memo[ $key ];
	}

	public static function course_post( int $course_id, string $lang ): int {
		$object = get_queried_object();
		if ( $object instanceof \WP_Post && PostTypes::COURSE === $object->post_type && 'publish' === $object->post_status && Switcher::current() === $lang ) {
			$page_course = Services::course_repo()->id_for_post( (int) $object->ID );
			if ( $page_course === $course_id ) {
				return (int) $object->ID;
			}
		}
		return Services::posts()->for_objects( ObjectType::COURSE, array( $course_id ), $lang )[ $course_id ] ?? 0;
	}

	public static function item_url( int $course_id, int $item_id, string $lang = '' ): string {
		$lang = '' !== $lang ? $lang : Switcher::current();
		$key  = $course_id . ':' . $item_id . ':' . $lang;
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$url  = '';
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null !== $item && $item->course_id === $course_id ) {
			$course_post = self::course_post( $course_id, $lang );
			$unit_post   = Services::posts()->for_objects( ObjectType::UNIT, array( $item->unit_id ), $lang )[ $item->unit_id ] ?? 0;
			$url         = self::build( $course_post, $unit_post );
		}
		self::$memo[ $key ] = $url;
		return $url;
	}

	public static function first_item_url( int $course_id, int $user_id ): string {
		$outline   = Learner::outline( $course_id );
		$decisions = Services::gate()->open_items( $user_id, $outline );
		$statuses  = Learner::item_statuses( $user_id, $course_id );
		foreach ( $outline->items as $item ) {
			$allowed = isset( $decisions[ $item->id ] ) && $decisions[ $item->id ]->allowed;
			$done    = ProgressStatus::COMPLETED === ( $statuses[ $item->id ] ?? ProgressStatus::NOT_STARTED );
			if ( $allowed && ! $done ) {
				return self::item_url( $course_id, $item->id );
			}
		}
		return '';
	}

	public static function next_item_url( int $course_id, int $item_id ): string {
		$next = Services::curriculum_repo()->outline( $course_id )->next_after( $item_id );
		return null === $next ? '' : self::item_url( $course_id, $next->id );
	}

	public static function build( int $course_post_id, int $unit_post_id ): string {
		$course = $course_post_id > 0 ? get_post( $course_post_id ) : null;
		$unit   = $unit_post_id > 0 ? get_post( $unit_post_id ) : null;
		if ( ! $course instanceof \WP_Post || ! $unit instanceof \WP_Post || '' === $course->post_name || '' === $unit->post_name ) {
			return '';
		}
		global $wp_rewrite;
		$link  = Services::posts()->permalink( $course_post_id );
		$parts = '' !== $link ? wp_parse_url( $link ) : false;
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) ) {
			return '';
		}
		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! $wp_rewrite->using_permalinks() ) {
			$args = array();
			if ( isset( $parts['query'] ) ) {
				wp_parse_str( $parts['query'], $args );
			}
			$keep = array();
			foreach ( $args as $key => $value ) {
				if ( is_scalar( $value ) && ! in_array( (string) $key, array( 'p', 'page_id', 'post_type', 'name', 'preview', PostTypes::COURSE ), true ) ) {
					$keep[ (string) $key ] = rawurlencode( (string) $value );
				}
			}
			$keep[ Router::COURSE_VAR ] = $course->post_name;
			$keep[ Router::LESSON_VAR ] = $unit->post_name;
			$base                       = ( $parts['scheme'] ?? 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
			return add_query_arg( $keep, $base );
		}
		$path = user_trailingslashit( trailingslashit( $parts['path'] ?? '/' ) . $unit->post_name );
		$url  = ( $parts['scheme'] ?? 'http' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $path;
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$url .= '?' . $parts['query'];
		}
		return $url;
	}

	public static function reset(): void {
		self::$memo = array();
	}
}
