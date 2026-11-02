<?php

namespace RoosterLMS\CourseBuilder;

use RoosterLMS\Content\Course;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PublishChecks {

	public const REFUSED = 'rooster_lms_publish_checks';

	public const MAX = 50;

	public const LEVEL_BLOCK = 'block';

	public const LEVEL_WARNING = 'warning';

	public static function run( Course $course, \WP_Post $post ): array {
		$out = array();
		if ( '' === trim( wp_strip_all_tags( $post->post_title ) ) ) {
			$out[] = self::failure( 'title', __( 'Give the course a title.', 'rooster-lms' ), 'settings', 'main', 'title' );
		}
		if ( 0 === self::item_count( $course->id ) ) {
			$out[] = self::failure( 'items', __( 'Add at least one lesson or quiz to the curriculum.', 'rooster-lms' ), 'curriculum', '', '' );
		}
		if ( 0 !== ( $course->coming_soon_flags & 1 ) && null !== $course->available_from && $course->available_from <= Transaction::now() ) {
			$out[] = self::failure( 'coming_soon', __( 'The coming-soon launch date has passed: move it to the future or switch coming soon off.', 'rooster-lms' ), 'settings', 'access', 'launch' );
		}
		$filtered = apply_filters( 'rooster_lms_course_publish_checks', $out, $course, $post );
		return self::clean( is_array( $filtered ) ? $filtered : $out );
	}

	public static function publish( Course $course, \WP_Post $post, int $user_id, bool $dry_run = false ): array {
		$checks = self::run( $course, $post );
		if ( array() !== self::blocking( $checks ) || $dry_run || 'publish' === $post->post_status ) {
			return array(
				'status'    => $post->post_status,
				'checks'    => $checks,
				'published' => false,
			);
		}
		$status = user_can( $user_id, 'publish_post', $post->ID ) ? 'publish' : 'pending';
		$result = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => $status,
			),
			true
		);
		clean_post_cache( $post->ID );
		Services::course_repo()->forget( array( $course->id ), array( $post->ID ) );
		$now = get_post( $post->ID );
		return array(
			'status'    => null === $now ? $status : $now->post_status,
			'checks'    => $checks,
			'published' => ! is_wp_error( $result ) && null !== $now && 'publish' === $now->post_status,
		);
	}

	public static function blocking( array $checks ): array {
		return array_values( array_filter( $checks, static fn( array $c ): bool => self::LEVEL_WARNING !== ( $c['level'] ?? self::LEVEL_BLOCK ) ) );
	}

	public static function failure( string $key, string $message, string $tab, string $section, string $field, string $level = self::LEVEL_BLOCK ): array {
		return array(
			'key'     => $key,
			'message' => $message,
			'tab'     => $tab,
			'section' => $section,
			'field'   => $field,
			'level'   => self::LEVEL_WARNING === $level ? self::LEVEL_WARNING : self::LEVEL_BLOCK,
		);
	}

	private static function clean( array $list ): array {
		$out  = array();
		$seen = array();
		foreach ( $list as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key     = sanitize_key( (string) ( $row['key'] ?? '' ) );
			$message = trim( wp_strip_all_tags( (string) ( $row['message'] ?? '' ) ) );
			if ( '' === $key || '' === $message || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = self::failure( $key, $message, sanitize_key( (string) ( $row['tab'] ?? '' ) ), sanitize_key( (string) ( $row['section'] ?? '' ) ), sanitize_key( (string) ( $row['field'] ?? '' ) ), (string) ( $row['level'] ?? '' ) );
			if ( count( $out ) >= self::MAX ) {
				break;
			}
		}
		return $out;
	}

	private static function item_count( int $course_id ): int {
		global $wpdb;
		return (int) \RoosterLMS\Data\Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND state = 1', \RoosterLMS\Data\Db::table( 'items' ), $course_id ) );
	}
}
