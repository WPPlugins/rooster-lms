<?php

namespace RoosterLMS\Import\Legacy;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Routing\Urls;

defined( 'ABSPATH' ) || exit;

final class Redirects {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 5 );
	}

	public function maybe_redirect(): void {
		if ( ! is_404() || is_admin() ) {
			return;
		}
		global $wp;
		$path   = $wp instanceof \WP && is_string( $wp->request ) ? $wp->request : '';
		$target = self::target( $path, get_current_user_id() );
		if ( '' !== $target && wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target ), 301 ) ) {
			exit;
		}
	}

	public static function target( string $path, int $user_id ): string {
		$routes = (array) Settings::get( 'legacy_routes' );
		if ( array() === $routes ) {
			return '';
		}
		$parts = array_values( array_filter( array_map( 'rawurldecode', explode( '/', trim( $path, '/' ) ) ), static fn( string $p ): bool => '' !== $p ) );
		$lang  = '';
		if ( count( $parts ) > 1 && in_array( Language::normalize( $parts[0] ), Providers::current()->languages(), true ) && ! in_array( $parts[0], $routes, true ) ) {
			$lang = Language::normalize( (string) array_shift( $parts ) );
		}
		$bases = array_map( static fn( string $b ): string => rawurldecode( $b ), $routes );
		$count = count( $parts );
		if ( 2 === $count && ( $bases['course'] ?? null ) === $parts[0] ) {
			return self::course( $parts[1], $lang, $user_id );
		}
		if ( 3 === $count && ( $bases['player'] ?? null ) === $parts[0] && ctype_digit( $parts[2] ) ) {
			return self::player( $parts[1], (int) $parts[2], $lang, $user_id );
		}
		if ( 2 === $count && ( $bases['category'] ?? null ) === $parts[0] ) {
			return self::category( $parts[1] );
		}
		if ( 2 === $count && ( $bases['lesson'] ?? null ) === $parts[0] ) {
			return self::lesson( $parts[1], $lang, $user_id );
		}
		if ( $count >= 2 && $count <= 4 && ( $bases['account'] ?? null ) === $parts[0] ) {
			return self::account( array_slice( $parts, 1 ) );
		}
		return '';
	}

	private static function account( array $rest ): string {
		if ( ! \RoosterLMS\Account\AccountUrls::has_page() ) {
			return '';
		}
		$slug    = (string) ( $rest[0] ?? '' );
		$section = self::ACCOUNT_SECTIONS[ $slug ] ?? '';
		$mode    = in_array( $section, array( 'analytics', 'students', 'organisation' ), true ) ? 'staff' : '';
		$args    = array();
		if ( 'analytics' === $section && 'course' === ( $rest[1] ?? '' ) && isset( $rest[2] ) && ctype_digit( $rest[2] ) ) {
			$course = (int) ( \RoosterLMS\Import\MasterStudy\Site::objects_of( ObjectType::COURSE, array( (int) $rest[2] ) )[ (int) $rest[2] ] ?? 0 );
			if ( $course > 0 ) {
				$args['rl_course'] = $course;
			}
		}
		return \RoosterLMS\Account\AccountUrls::url( $section, $mode, $args );
	}

	public const ACCOUNT_SECTIONS = array(
		'enrolled-courses'  => 'courses',
		'my-certificates'   => 'certificates',
		'enrolled-quizzes'  => 'quizzes',
		'settings'          => 'settings',
		'chat'              => 'messages',
		'announcement'      => 'announcements',
		'analytics'         => 'analytics',
		'enrolled-students' => 'students',
		'enterprise-groups' => 'organisation',
	);

	private static function adopted_course( string $slug, string $lang ): ?array {
		$row = self::adopted_post( $slug, PostTypes::COURSE, ObjectType::COURSE, $lang );
		return null === $row ? null : array( $row['object_id'], $row['lang'] );
	}

	private static function adopted_post( string $slug, string $type, ObjectType $kind, string $lang ): ?array {
		global $wpdb;
		$name = sanitize_title_for_query( $slug );
		if ( '' === $name ) {
			return null;
		}
		$rows = Db::rows(

				"SELECT p.ID, op.object_id, op.lang FROM %i p
				JOIN %i m ON m.object_type = %d AND m.object_id = p.ID AND m.source_lms = %s AND m.source_type = 'post'
				JOIN %i op ON op.post_id = p.ID AND op.object_type = %d
				WHERE p.post_name = %s AND p.post_type = %s ORDER BY p.ID LIMIT 10",
				$wpdb->posts,
				Db::table( 'import_map' ),
				ImportObject::POST->value,
				Schema::SOURCE,
				Db::table( 'object_posts' ),
				$kind->value,
				$name,
				$type

		);
		if ( array() === $rows ) {
			$rows = Db::rows(

					"SELECT p.ID, op.object_id, op.lang FROM %i om
					JOIN %i p ON p.ID = om.post_id AND p.post_type = %s
					JOIN %i m ON m.object_type = %d AND m.object_id = p.ID AND m.source_lms = %s AND m.source_type = 'post'
					JOIN %i op ON op.post_id = p.ID AND op.object_type = %d
					WHERE om.meta_key = '_wp_old_slug' AND om.meta_value = %s ORDER BY p.ID LIMIT 10",
					$wpdb->postmeta,
					$wpdb->posts,
					$type,
					Db::table( 'import_map' ),
					ImportObject::POST->value,
					Schema::SOURCE,
					Db::table( 'object_posts' ),
					$kind->value,
					$name

			);
		}
		$pick = null;
		foreach ( $rows as $row ) {
			if ( null === $pick || ( '' !== $lang && (string) $row['lang'] === $lang ) ) {
				$pick = $row;
			}
		}
		return null === $pick ? null : array(
			'post'      => (int) $pick['ID'],
			'object_id' => (int) $pick['object_id'],
			'lang'      => (string) $pick['lang'],
		);
	}

	private static function listable( int $course_id, int $user_id ): bool {
		$course = Services::course_repo()->get( $course_id );
		return null !== $course && Services::visibility()->can_list_course( Services::visibility()->viewer( $user_id ), $course );
	}

	private static function course( string $slug, string $lang, int $user_id ): string {
		$found = self::adopted_course( $slug, $lang );
		if ( null === $found || ! self::listable( $found[0], $user_id ) ) {
			return '';
		}
		return Urls::course_url( $found[0], $found[1] );
	}

	private static function player( string $slug, int $lesson_id, string $lang, int $user_id ): string {
		$found = self::adopted_course( $slug, $lang );
		if ( null === $found || ! self::listable( $found[0], $user_id ) ) {
			return '';
		}
		list( $course_id, $post_lang ) = $found;
		$unit                          = (int) Db::value( 'SELECT object_id FROM %i WHERE post_id = %d AND object_type = %d', Db::table( 'object_posts' ), $lesson_id, ObjectType::UNIT->value );
		$item                          = $unit > 0 ? (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d AND state = 1', Db::table( 'items' ), $course_id, $unit ) : 0;
		if ( $item <= 0 ) {
			$course = Services::course_repo()->get( $course_id );
			$item   = null === $course ? 0 : (int) Db::value( "SELECT object_id FROM %i WHERE source_lms = %s AND source_type = 'package_item' AND source_key = %s", Db::table( 'import_map' ), Schema::SOURCE, (string) $course->home_post_id );
		}
		$url = $item > 0 ? Urls::item_url( $course_id, $item, $post_lang ) : '';
		return '' !== $url ? $url : Urls::course_url( $course_id, $post_lang );
	}

	private static function category( string $slug ): string {
		global $wpdb;
		$term     = (int) Db::value(

				"SELECT t.term_id FROM %i t JOIN %i tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
				JOIN %i m ON m.object_type = %d AND m.object_id = t.term_id AND m.source_lms = %s AND m.source_type = 'term'
				WHERE t.slug = %s ORDER BY t.term_id LIMIT 1",
				$wpdb->terms,
				$wpdb->term_taxonomy,
				Taxonomies::COURSE_CATEGORY,
				Db::table( 'import_map' ),
				ImportObject::TERM->value,
				Schema::SOURCE,
				sanitize_title_for_query( $slug )

		);
		$category = $term > 0 ? Services::category_repo()->for_term( $term ) : null;
		if ( null === $category || ! $category->is_active() ) {
			return '';
		}
		$link = get_term_link( $term, Taxonomies::COURSE_CATEGORY );
		return is_string( $link ) ? $link : '';
	}

	private static function lesson( string $slug, string $lang, int $user_id ): string {
		$found = self::adopted_post( $slug, PostTypes::LESSON, ObjectType::UNIT, $lang );
		if ( null === $found ) {
			return '';
		}
		foreach ( Services::curriculum_repo()->placements_for_units( array( $found['object_id'] ) )[ $found['object_id'] ] ?? array() as $item ) {
			if ( self::listable( $item->course_id, $user_id ) ) {
				$url = Urls::item_url( $item->course_id, $item->id, $found['lang'] );
				if ( '' !== $url ) {
					return $url;
				}
			}
		}
		return '';
	}
}
