<?php

namespace RoosterLMS\Routing;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostPrimer;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\ContentLanguage;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class Router {

	public const COURSE_VAR  = 'rooster_lms_course';
	public const LESSON_VAR  = 'rooster_lms_lesson';
	public const PERMASTRUCT = 'rooster_lms_lesson_in_course';

	private static bool $registered = false;

	private static ?array $requested = null;

	private static bool $plain = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'add_rewrite_rules' ), 4 );
		add_filter( 'query_vars', array( $this, 'query_vars' ), 10, 1 );
		add_filter( 'rewrite_rules_array', array( $this, 'rules_first' ), 1000, 1 );
		add_filter( 'pll_rewrite_rules', array( $this, 'polylang_rules' ), 10, 1 );
		add_filter( 'request', array( $this, 'resolve' ), 10, 1 );
		add_action( 'template_redirect', array( $this, 'redirects' ), 1 );
		add_filter( 'post_type_link', array( $this, 'lesson_link' ), 10, 2 );
		add_filter( 'redirect_canonical', array( $this, 'canonical' ), 10, 1 );
	}

	public static function add_rewrite_rules(): void {
		$base = Settings::base( 'course_base' );
		add_rewrite_tag( '%' . self::COURSE_VAR . '%', '(?!(?:page|feed|embed)/)([^/]+)' );
		add_rewrite_tag( '%' . self::LESSON_VAR . '%', '(?!(?:[0-9]+|feed|rdf|rss|rss2|atom|page|embed|trackback|attachment|comment-page-[0-9]+)/?$)([^/]+)' );
		add_permastruct(
			self::PERMASTRUCT,
			$base . '/%' . self::COURSE_VAR . '%/%' . self::LESSON_VAR . '%',
			array(
				'with_front'  => false,
				'walk_dirs'   => false,
				'paged'       => false,
				'feed'        => false,
				'forcomments' => false,
				'endpoints'   => false,
				'ep_mask'     => EP_NONE,
			)
		);
	}

	public function query_vars( $vars ) {
		if ( ! is_array( $vars ) ) {
			return $vars;
		}
		foreach ( array( self::COURSE_VAR, self::LESSON_VAR ) as $var ) {
			if ( ! in_array( $var, $vars, true ) ) {
				$vars[] = $var;
			}
		}
		return $vars;
	}

	public function rules_first( $rules ) {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}
		$ours  = array();
		$other = array();
		foreach ( $rules as $match => $rewrite ) {
			if ( is_string( $rewrite ) && str_contains( $rewrite, self::LESSON_VAR . '=' ) ) {
				$ours[ $match ] = $rewrite;
			} else {
				$other[ $match ] = $rewrite;
			}
		}
		return array() === $ours ? $rules : $ours + $other;
	}

	public function polylang_rules( $types ) {
		if ( is_array( $types ) && ! in_array( self::PERMASTRUCT, $types, true ) ) {
			$types[] = self::PERMASTRUCT;
		}
		return $types;
	}

	public function resolve( $query_vars ) {
		RouteContext::reset();
		self::$requested = null;
		if ( ! is_array( $query_vars ) || ! isset( $query_vars[ self::COURSE_VAR ], $query_vars[ self::LESSON_VAR ] ) ) {
			return $query_vars;
		}
		$course_slug = is_scalar( $query_vars[ self::COURSE_VAR ] ) ? sanitize_title_for_query( (string) $query_vars[ self::COURSE_VAR ] ) : '';
		$lesson_slug = is_scalar( $query_vars[ self::LESSON_VAR ] ) ? sanitize_title_for_query( (string) $query_vars[ self::LESSON_VAR ] ) : '';
		$rest        = $query_vars;
		unset( $rest[ self::COURSE_VAR ], $rest[ self::LESSON_VAR ] );
		$not_found = array( 'error' => '404' );
		if ( '' === $course_slug || '' === $lesson_slug ) {
			return $not_found;
		}
		$lang      = Switcher::current();
		$course_id = self::course_for_slug( $course_slug, $lang );
		if ( $course_id <= 0 || ! Services::gate()->can_view_course( get_current_user_id(), $course_id )->allowed ) {
			return $not_found;
		}
		$ref = Services::curriculum_repo()->find_item_by_unit_post_slug( $course_id, $lesson_slug, $lang );
		if ( null === $ref ) {
			return $not_found;
		}
		$lang    = self::content_language( $ref->post_id, $lang );
		$post_id = Services::posts()->for_objects( ObjectType::UNIT, array( $ref->unit_id ), $lang )[ $ref->unit_id ] ?? 0;
		$type    = $post_id > 0 ? get_post_type( $post_id ) : false;
		if ( ! in_array( $type, array( PostTypes::LESSON, PostTypes::QUIZ ), true ) ) {
			return $not_found;
		}
		RouteContext::set( $course_id, $ref->item_id, $ref->unit_id );
		self::$requested   = array( $course_slug, $lesson_slug );
		$rest['post_type'] = $type;
		$rest['p']         = $post_id;
		return $rest;
	}

	public function redirects(): void {
		if ( is_feed() || is_embed() || is_preview() ) {
			return;
		}
		$target = self::redirect_target();
		if ( '' !== $target && wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target ), 301 ) ) {
			exit;
		}
	}

	public static function redirect_target(): string {
		if ( RouteContext::item_id() > 0 ) {
			if ( null === self::$requested ) {
				return '';
			}
			$lang        = Switcher::current();
			$course_post = Services::posts()->for_objects( ObjectType::COURSE, array( RouteContext::course_id() ), $lang )[ RouteContext::course_id() ] ?? 0;
			$lesson_post = (int) get_queried_object_id();
			$course      = $course_post > 0 ? get_post( $course_post ) : null;
			$lesson      = $lesson_post > 0 ? get_post( $lesson_post ) : null;
			if ( ! $course instanceof \WP_Post || ! $lesson instanceof \WP_Post ) {
				return '';
			}
			if ( sanitize_title_for_query( $course->post_name ) === self::$requested[0] && sanitize_title_for_query( $lesson->post_name ) === self::$requested[1] ) {
				return '';
			}
			return Urls::item_url( RouteContext::course_id(), RouteContext::item_id(), $lang );
		}
		if ( ! is_singular( array( PostTypes::LESSON, PostTypes::QUIZ ) ) ) {
			return '';
		}
		$post_id = (int) get_queried_object_id();
		$item    = $post_id > 0 ? Context::single_placement( $post_id ) : null;
		if ( null === $item ) {
			return '';
		}
		$lang = Services::unit_repo()->langs_for_posts( array( $post_id ) )[ $post_id ] ?? '';
		return Urls::build(
			Services::posts()->for_objects( ObjectType::COURSE, array( $item->course_id ), '' !== $lang ? $lang : Switcher::current() )[ $item->course_id ] ?? 0,
			$post_id
		);
	}

	public static function plain_links( callable $callback ) {
		$before      = self::$plain;
		self::$plain = true;
		try {
			return $callback();
		} finally {
			self::$plain = $before;
		}
	}

	public function lesson_link( $link, $post ) {
		if ( self::$plain || ! $post instanceof \WP_Post || ! Context::is_unit_post( $post ) || ! is_string( $link ) ) {
			return $link;
		}
		if ( in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft', 'future', 'trash' ), true ) || '' === $post->post_name ) {
			return $link;
		}
		global $wpdb;
		$before  = (int) $wpdb->num_queries;
		$post_id = (int) $post->ID;
		if ( ! Services::unit_repo()->knows_post( $post_id ) ) {
			PostPrimer::prime_cached_units( $post_id );
		}
		$unit_id = Services::unit_repo()->id_for_post( $post_id );
		$url     = '';
		if ( $unit_id > 0 ) {
			$placements = Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array();
			$course_id  = 0;
			foreach ( $placements as $item ) {
				if ( RouteContext::course_id() > 0 && RouteContext::course_id() === $item->course_id ) {
					$course_id = $item->course_id;
				}
			}
			if ( 0 === $course_id && 1 === count( $placements ) ) {
				$course_id = $placements[0]->course_id;
			}
			if ( $course_id > 0 ) {
				$lang        = Services::unit_repo()->langs_for_posts( array( $post_id ) )[ $post_id ] ?? '';
				$course_post = Services::posts()->for_objects( ObjectType::COURSE, array( $course_id ), '' !== $lang ? $lang : Switcher::current() )[ $course_id ] ?? 0;
				$url         = Urls::build( $course_post, $post_id );
			}
		}
		if ( (int) $wpdb->num_queries > $before ) {
			++PostPrimer::$misses;
		}
		return '' !== $url ? $url : $link;
	}

	public function canonical( $redirect_url ) {
		if ( RouteContext::item_id() > 0 ) {
			return false;
		}
		return is_string( $redirect_url ) && self::unpublished_target( $redirect_url ) ? false : $redirect_url;
	}

	private static function unpublished_target( string $url ): bool {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return false;
		}
		$args = array();
		wp_parse_str( $query, $args );
		$id   = isset( $args['p'] ) && is_scalar( $args['p'] ) ? (int) $args['p'] : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		return $post instanceof \WP_Post && str_starts_with( $post->post_type, 'rooster_' ) && 'publish' !== $post->post_status;
	}

	private static function content_language( int $post_id, string $lang ): string {
		$provider = Providers::current();
		if ( ! $provider instanceof ContentLanguage || ! $provider->language_from_content() ) {
			return $lang;
		}
		$post_lang = Services::unit_repo()->langs_for_posts( array( $post_id ) )[ $post_id ] ?? '';
		if ( '' === $post_lang || $post_lang === $lang ) {
			return $lang;
		}
		$provider->switch_language( $post_lang );
		return $post_lang;
	}

	private static function course_for_slug( string $slug, string $lang ): int {
		$post_ids = get_posts(
			array(
				'name'        => $slug,
				'post_type'   => PostTypes::COURSE,
				'post_status' => 'any',
				'numberposts' => 10,
				'fields'      => 'ids',
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
		$map      = Services::course_repo()->ids_for_posts( array_map( 'intval', $post_ids ) );
		$courses  = array_values( array_unique( $map ) );
		if ( count( $courses ) <= 1 ) {
			return $courses[0] ?? 0;
		}
		$posts = array_keys( $map );
		$match = Db::col(

				'SELECT object_id FROM %i WHERE object_type = %d AND lang = %s AND post_id IN (' . implode( ',', array_fill( 0, count( $posts ), '%d' ) ) . ') ORDER BY object_id',
				array_merge( array( Db::table( 'object_posts' ), ObjectType::COURSE->value, $lang ), $posts )

		);
		if ( array() !== $match ) {
			return (int) $match[0];
		}
		sort( $courses );
		return $courses[0];
	}
}
