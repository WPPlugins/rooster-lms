<?php

namespace RoosterLMS\CourseInfo;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class PageTemplates {

	private static array $memo = array();

	public static function register(): void {
		add_filter( 'single_template_hierarchy', array( self::class, 'hierarchy' ), 10, 1 );
		add_filter( 'template_include', array( self::class, 'template_include' ), 30, 1 );
		add_action( 'template_redirect', array( self::class, 'render_elementor' ), 20 );
	}

	public static function render_elementor(): void {
		if ( ! is_singular( PostTypes::COURSE ) || ! has_filter( 'rooster/lms/render_page_template' ) ) {
			return;
		}
		$key = self::current();
		if ( ! str_starts_with( $key, 'elementor-' ) ) {
			return;
		}
		$post      = get_queried_object();
		$course_id = $post instanceof \WP_Post ? Services::courses()->resolve_post( (int) $post->ID ) : 0;
		if ( true === apply_filters( 'rooster/lms/render_page_template', false, $key, $course_id ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores -- The Rooster Zero theme's filter (contract C5).
			self::end_request();
		}
	}

	private static function end_request(): void {
		if ( apply_filters( 'rooster_lms_elementor_page_exit', true ) ) {
			exit;
		}
	}

	public static function clean( string $key ): string {
		$key = strtolower( trim( $key ) );
		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $key ) ? $key : '';
	}

	public static function resolve( int $course_id ): string {
		if ( isset( self::$memo[ $course_id ] ) ) {
			return self::$memo[ $course_id ];
		}
		if ( true !== Settings::get( 'page_templates_in_use' ) ) {
			return '';
		}
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			return '';
		}
		$key = $course->page_template;
		if ( '' === $key ) {
			$key = (string) Db::value(

					"SELECT c.page_template FROM %i co JOIN %i c ON c.id = co.category_id WHERE co.object_type = %d AND co.object_id = %d AND c.state = 1 AND c.page_template <> '' ORDER BY c.id LIMIT 1",
					Db::table( 'category_objects' ),
					Db::table( 'categories' ),
					ObjectType::COURSE->value,
					$course_id

			);
		}
		self::$memo[ $course_id ] = $key;
		return $key;
	}

	public static function set_category( int $category_id, string $key, Actor $actor ): void {
		Authorize::manage_categories( $actor );
		$clean = self::clean( $key );
		if ( '' !== trim( $key ) && '' === $clean ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'page_template' ) );
		}
		if ( null === Services::category_repo()->get( $category_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Db::query( 'UPDATE %i SET page_template = %s WHERE id = %d', Db::table( 'categories' ), $clean, $category_id );
		self::mark_used( $clean );
		Services::category_repo()->forget();
		self::forget();
	}

	public static function of_category( int $category_id ): string {
		return (string) Db::value( 'SELECT page_template FROM %i WHERE id = %d', Db::table( 'categories' ), $category_id );
	}

	public static function hierarchy( $templates ) {
		if ( ! is_array( $templates ) || ! is_singular( PostTypes::COURSE ) ) {
			return $templates;
		}
		$key = self::current();
		return '' === $key || str_starts_with( $key, 'elementor-' ) ? $templates : array_values( array_unique( array_merge( array( $key ), $templates ) ) );
	}

	public static function template_include( $template ) {
		if ( ! is_string( $template ) || wp_is_block_theme() || ! is_singular( PostTypes::COURSE ) ) {
			return $template;
		}
		$key = self::current();
		if ( '' === $key || str_starts_with( $key, 'elementor-' ) ) {
			return $template;
		}
		$found = locate_template( array( $key . '.php', 'rooster-lms/' . $key . '.php' ) );
		return '' !== $found ? $found : $template;
	}

	private static function current(): string {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		$course_id = Services::courses()->resolve_post( (int) $post->ID );
		return $course_id > 0 ? self::resolve( $course_id ) : '';
	}

	public static function mark_used( string $key ): void {
		if ( '' !== $key && true !== Settings::get( 'page_templates_in_use' ) ) {
			Settings::update( array( 'page_templates_in_use' => true ) );
		}
	}

	public static function forget(): void {
		self::$memo = array();
	}
}
