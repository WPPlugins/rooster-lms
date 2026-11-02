<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Data\Db;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Persons\Render\PagePerson;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class FrontHooks {

	public const STYLE = 'rooster-lms-persons';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'register_style' ), 6 );
		add_filter( 'block_type_metadata', array( self::class, 'block_style' ) );
		add_action( 'wp_footer', array( JsonLd::class, 'print_footer' ) );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_action( 'template_redirect', array( self::class, 'guard' ), 1 );
		add_filter( 'old_slug_redirect_post_id', array( self::class, 'old_slug_post_id' ), 20, 1 );
		add_filter( 'request', array( self::class, 'resolve_person' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'sitemap_args' ), 10, 2 );
		add_action( 'pre_get_posts', array( self::class, 'search_query' ) );
		add_filter( 'rest_' . PersonsModule::POST_TYPE . '_query', array( self::class, 'rest_query' ) );
		add_filter( 'oembed_response_data', array( self::class, 'oembed_data' ), 10, 2 );
	}

	public static function oembed_data( $data, $post ) {
		if ( is_array( $data ) && $post instanceof \WP_Post && PersonsModule::POST_TYPE === $post->post_type ) {
			unset( $data['author_name'], $data['author_url'] );
		}
		return $data;
	}

	public static function register_style(): void {
		if ( ! wp_style_is( Assets::UI, 'registered' ) ) {
			Assets::register_assets();
		}
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			wp_register_style( self::STYLE, plugins_url( 'assets/ui/persons.css', ROOSTER_LMS_FILE ), array( Assets::UI_CARD, Assets::UI_BUTTON ), Assets::ver( 'persons.css' ) );
		}
	}

	public static function enqueue_style(): void {
		self::register_style();
		wp_enqueue_style( self::STYLE );
	}

	public static function block_style( $metadata ) {
		if ( ! is_array( $metadata ) || ! in_array( $metadata['name'] ?? '', array( 'rooster-lms/persons', 'rooster-lms/person-groups', 'rooster-lms/person' ), true ) ) {
			return $metadata;
		}
		self::register_style();
		$style             = $metadata['style'] ?? array();
		$style             = is_array( $style ) ? $style : array( $style );
		$style[]           = self::STYLE;
		$metadata['style'] = array_values( array_unique( $style ) );
		return $metadata;
	}

	public static function robots( $robots ) {
		if ( ! is_array( $robots ) || ! is_singular( PersonsModule::POST_TYPE ) ) {
			return $robots;
		}
		$person = PagePerson::current();
		if ( null !== $person && $person->noindex() ) {
			$robots['noindex'] = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}

	public static function resolve_person( $vars ) {
		if ( ! is_array( $vars ) || is_admin() ) {
			return $vars;
		}
		$slug = $vars[ PersonsModule::POST_TYPE ] ?? ( PersonsModule::POST_TYPE === ( $vars['post_type'] ?? '' ) ? ( $vars['name'] ?? null ) : null );
		if ( ! is_string( $slug ) || '' === $slug || str_contains( $slug, '/' ) ) {
			return $vars;
		}
		$slug    = sanitize_title( rawurldecode( $slug ) );
		$asked   = isset( $vars['lang'] ) && is_string( $vars['lang'] ) ? \RoosterLMS\I18n\Names::match( $vars['lang'] ) : '';
		$lang    = '' !== $asked ? $asked : \RoosterLMS\I18n\Names::match( \RoosterLMS\I18n\Switcher::current() );
		$default = \RoosterLMS\I18n\Names::default_language();
		try {
			$rows = Db::rows( 'SELECT op.post_id AS rl_post_id, op.lang AS rl_lang, p.* FROM %i op JOIN %i p ON p.id = op.object_id WHERE p.slug = %s AND op.object_type = %d AND op.lang IN (%s, %s)', Db::table( 'object_posts' ), Db::table( 'persons' ), $slug, ObjectType::PERSON->value, '' !== $lang ? $lang : $default, $default );
		} catch ( \RoosterLMS\Data\DbError $e ) {
			unset( $e );
			return $vars;
		}
		$found = null;
		foreach ( $rows as $row ) {
			if ( null === $found || ( '' !== $lang && $lang === (string) $row['rl_lang'] ) ) {
				$found = $row;
			}
		}
		if ( null === $found ) {
			return $vars;
		}
		$post_id = (int) $found['rl_post_id'];
		unset( $vars[ PersonsModule::POST_TYPE ], $vars['name'], $vars['pagename'] );
		$vars['p']         = $post_id;
		$vars['post_type'] = PersonsModule::POST_TYPE;
		unset( $found['rl_post_id'], $found['rl_lang'] );
		PagePerson::seed( $post_id, Person::from_row( $found ) );
		return $vars;
	}

	public static function guard(): void {
		if ( ! is_singular( PersonsModule::POST_TYPE ) ) {
			return;
		}
		$person = PagePerson::current();
		if ( null === $person ) {
			return;
		}
		if ( ! self::shown( $person ) ) {
			self::not_found();
		}
	}

	public static function shown( ?Person $person ): bool {
		if ( null === $person || ! $person->is_published() || ! $person->has_page() ) {
			return false;
		}
		if ( null !== ApparentRoot::node() ) {
			$links = array_values( array_filter( \RoosterLMS\Domain\Services::person_repo()->links_of( $person->id ), static fn( PersonLink $l ): bool => LinkState::ACTIVE === $l->state ) );
			return array() === $links || array() !== ApparentRoot::visible( $links );
		}
		return true;
	}

	public static function old_slug_post_id( $post_id ) {
		if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 || PersonsModule::POST_TYPE !== get_post_type( (int) $post_id ) ) {
			return $post_id;
		}
		return self::shown( PagePerson::for_post( (int) $post_id ) ) ? $post_id : 0;
	}

	private static function not_found(): void {
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		add_filter( 'redirect_canonical', '__return_false' );
		status_header( 404 );
		nocache_headers();
	}

	public static function sitemap_args( $args, $post_type = '' ) {
		if ( ! is_array( $args ) || PersonsModule::POST_TYPE !== $post_type ) {
			return $args;
		}
		$hidden = array_merge( self::noindex_posts(), self::above_root_posts() );
		if ( array() !== $hidden ) {
			$args['post__not_in'] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $args['post__not_in'] ?? array() ) ), $hidden ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- the posts of hidden persons only (a short list), on the person sitemap alone.
		}
		return $args;
	}

	public static function search_query( $query ): void {
		if ( ! $query instanceof \WP_Query || is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
			return;
		}
		$hidden = array_merge( self::noindex_posts(), self::above_root_posts() );
		if ( array() !== $hidden ) {
			$query->set( 'post__not_in', array_values( array_unique( array_merge( array_map( 'intval', (array) $query->get( 'post__not_in' ) ), $hidden ) ) ) );
		}
	}

	public static function rest_query( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$hidden = self::above_root_posts();
		if ( array() !== $hidden ) {
			$args['post__not_in'] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $args['post__not_in'] ?? array() ) ), $hidden ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- the posts of persons hidden above the apparent root only (a short list), on the persons REST list alone.
		}
		return $args;
	}

	public static function above_root_posts(): array {
		if ( null === ApparentRoot::node() ) {
			return array();
		}
		global $wpdb;
		$links = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE state = %d', Db::table( 'person_links' ), LinkState::ACTIVE->value ) as $row ) {
			$link = PersonLink::from_row( $row );
			if ( null !== $link ) {
				$links[] = $link;
			}
		}
		$hidden = array();
		foreach ( $links as $link ) {
			$hidden[ $link->person_id ] = $link->person_id;
		}
		foreach ( ApparentRoot::visible( $links ) as $link ) {
			unset( $hidden[ $link->person_id ] );
		}
		if ( array() === $hidden ) {
			return array();
		}
		return array_map(
			'intval',
			Db::col( SqlPart::of( 'SELECT post_id FROM %i WHERE object_type = %d', Db::table( 'object_posts' ), ObjectType::PERSON->value )->add( SqlPart::and_in( 'object_id', array_values( $hidden ) ) ) )
		);
	}

	public static function noindex_posts(): array {
		return array_map(
			'intval',
			Db::col( 'SELECT op.post_id FROM %i op JOIN %i p ON p.id = op.object_id AND ( p.flags & %d ) <> 0 WHERE op.object_type = %d', Db::table( 'object_posts' ), Db::table( 'persons' ), PersonFlags::NOINDEX, ObjectType::PERSON->value )
		);
	}
}
