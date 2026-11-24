<?php

namespace RoosterLMS\Routing;

use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Content\Viewer;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;

defined( 'ABSPATH' ) || exit;

final class ListingGuard {

	public const GUEST_QUERY_VAR = 'rooster_lms_guest';

	private const LISTING_SETTINGS = array( 'private_catalogue', 'org_catalogue_listing', 'learner_own_courses' );

	private static bool $registered = false;

	private static int $scheduler_depth = 0;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'posts_where', array( $this, 'posts_where' ), 10, 2 );
		add_filter( 'get_previous_post_where', array( $this, 'adjacent_where' ), 10, 5 );
		add_filter( 'get_next_post_where', array( $this, 'adjacent_where' ), 10, 5 );
		add_action( 'pre_get_comments', array( $this, 'comments_cache_domain' ), 10, 1 );
		add_filter( 'comments_clauses', array( $this, 'comments_clauses' ), 10, 2 );
		add_filter( 'comment_feed_where', array( $this, 'comment_feed_where' ), 10, 2 );
		add_filter( 'get_terms', array( $this, 'term_counts' ), 10, 4 );
		add_filter( 'wp_sitemaps_post_types', array( $this, 'sitemap_post_types' ), 10, 1 );
		add_filter( 'wp_sitemaps_taxonomies', array( $this, 'sitemap_taxonomies' ), 10, 1 );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'sitemap_query_args' ), 10, 2 );
		add_filter( 'oembed_request_post_id', array( $this, 'oembed_post_id' ), 10, 2 );
		add_filter( 'pre_redirect_guess_404_permalink', array( $this, 'guess_404' ), 10, 1 );
		add_action( 'template_redirect', array( $this, 'restricted_course' ), 5 );
		add_filter( 'redirect_canonical', array( $this, 'canonical_redirect' ), 10, 2 );
		add_filter( 'old_slug_redirect_post_id', array( $this, 'old_slug_post_id' ), 10, 1 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'settings_updated' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( $this, 'settings_added' ), 10, 2 );
		add_action( 'action_scheduler_before_execute', array( self::class, 'scheduler_enter' ), 0, 0 );
		add_action( 'action_scheduler_after_execute', array( self::class, 'scheduler_exit' ), PHP_INT_MAX, 0 );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'scheduler_exit' ), PHP_INT_MAX, 0 );
	}

	public static function applies( \WP_Query $query ): bool {
		$applies = self::context_applies()
			&& ! $query->get( 'suppress_filters' )
			&& self::names_our_types( $query->get( 'post_type' ) );
		return (bool) apply_filters( 'rooster_lms_listing_guard_applies', $applies, $query );
	}

	public static function in_background(): bool {
		return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || self::$scheduler_depth > 0;
	}

	public static function scheduler_enter(): void {
		++self::$scheduler_depth;
	}

	public static function scheduler_exit(): void {
		self::$scheduler_depth = max( 0, self::$scheduler_depth - 1 );
	}

	public function posts_where( $where, $query ) {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query || ! self::applies( $query ) ) {
			return $where;
		}
		$singular = $query->is_singular() && ! self::by_requested_id( $query );
		if ( $singular && ! self::names_our_types( $query->get( 'post_type' ), array( PostTypes::COURSE ) ) ) {
			return $where;
		}
		global $wpdb;
		$user_id = $query->get( self::GUEST_QUERY_VAR ) ? 0 : get_current_user_id();
		return $where . Db::prepared( Services::visibility()->posts_where( self::viewer( $user_id ), $wpdb->posts, $singular ) );
	}

	public function adjacent_where( $where, $in_same_term = false, $excluded_terms = '', $taxonomy = '', $post = null ) {
		unset( $in_same_term, $excluded_terms, $taxonomy );
		if ( ! is_string( $where ) || ! $post instanceof \WP_Post || ! in_array( $post->post_type, PostTypes::all(), true ) || ! self::context_applies() ) {
			return $where;
		}
		return $where . Db::prepared( Services::visibility()->posts_where( self::viewer( get_current_user_id() ), 'p', false ) );
	}

	public function comments_cache_domain( $query ): void {
		if ( ! $query instanceof \WP_Comment_Query ) {
			return;
		}
		$condition = self::comment_condition();
		if ( $condition->is_empty() ) {
			return;
		}
		$domain                            = $query->query_vars['cache_domain'] ?? 'core';
		$query->query_vars['cache_domain'] = ( is_string( $domain ) && '' !== $domain ? $domain : 'core' ) . ':rooster-lms:' . md5( Db::prepared( $condition ) );
	}

	public function comments_clauses( $clauses, $query ) {
		if ( ! is_array( $clauses ) || ! $query instanceof \WP_Comment_Query ) {
			return $clauses;
		}
		$condition = self::comment_condition();
		if ( $condition->is_empty() ) {
			return $clauses;
		}
		$where            = isset( $clauses['where'] ) && is_string( $clauses['where'] ) ? trim( $clauses['where'] ) : '';
		$clauses['where'] = ( '' === $where ? '' : $where . ' AND ' ) . Db::prepared( $condition );
		return $clauses;
	}

	public function comment_feed_where( $cwhere, $query ) {
		if ( ! is_string( $cwhere ) || ! $query instanceof \WP_Query || $query->is_singular() || ! self::applies( $query ) ) {
			return $cwhere;
		}
		$condition = self::comment_condition();
		return $condition->is_empty() ? $cwhere : $cwhere . ' AND ' . Db::prepared( $condition );
	}

	public function term_counts( $terms, $taxonomies = null, $args = array(), $term_query = null ) {
		unset( $taxonomies, $term_query );
		if ( ! is_array( $terms ) || array() === $terms || ! self::front_end() || self::is_term_cache_priming( $args ) ) {
			return $terms;
		}
		$ours = array();
		foreach ( $terms as $key => $term ) {
			if ( $term instanceof \WP_Term && in_array( $term->taxonomy, Taxonomies::all(), true ) ) {
				$ours[ $key ] = $term;
			}
		}
		if ( array() === $ours ) {
			return $terms;
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 && Users::can( $user_id, 'manage_rooster_lms_categories' ) ) {
			return $terms;
		}
		$viewer = self::viewer( $user_id );
		$pad    = is_array( $args ) && ! empty( $args['pad_counts'] );
		$counts = $viewer->guest_hidden ? array() : self::category_counts( $viewer, $ours, $pad );
		foreach ( $ours as $key => $term ) {
			$copy = clone $term;
			if ( Taxonomies::COURSE_TAG === $term->taxonomy ) {
				$copy->count = $viewer->course_staff && ! $viewer->guest_hidden ? (int) $term->count : 0;
			} else {
				$copy->count = $counts[ (int) $term->term_id ] ?? 0;
			}
			$terms[ $key ] = $copy;
		}
		return $terms;
	}

	public function sitemap_post_types( $post_types ) {
		if ( ! is_array( $post_types ) || ! Settings::get( 'private_catalogue' ) ) {
			return $post_types;
		}
		return array_diff_key( $post_types, array_flip( PostTypes::all() ) );
	}

	public function sitemap_taxonomies( $taxonomies ) {
		if ( ! is_array( $taxonomies ) || ! Settings::get( 'private_catalogue' ) ) {
			return $taxonomies;
		}
		return array_diff_key( $taxonomies, array_flip( Taxonomies::all() ) );
	}

	public function sitemap_query_args( $args, $post_type = '' ) {
		if ( ! is_array( $args ) || ! is_string( $post_type ) || ! in_array( $post_type, PostTypes::all(), true ) ) {
			return $args;
		}
		$args[ self::GUEST_QUERY_VAR ] = true;
		return $args;
	}

	public function oembed_post_id( $post_id, $url = '' ) {
		unset( $url );
		if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 || ! self::context_applies() || PostTypes::COURSE !== get_post_type( (int) $post_id ) ) {
			return $post_id;
		}
		$viewer = self::viewer( get_current_user_id() );
		return Services::visibility()->can_open_course_post( $viewer, (int) $post_id ) ? $post_id : 0;
	}

	public function restricted_course(): void {
		global $wp_query;
		if ( ! is_404() || ! $wp_query instanceof \WP_Query || ! self::context_applies() ) {
			return;
		}
		$name = $wp_query->get( 'name' );
		$type = $wp_query->get( 'post_type' );
		if ( ! is_string( $name ) || '' === $name || PostTypes::COURSE !== ( is_array( $type ) ? ( $type[0] ?? '' ) : $type ) ) {
			return;
		}
		$post = get_page_by_path( $name, OBJECT, PostTypes::COURSE );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return;
		}
		$course_id = Services::courses()->resolve_post( (int) $post->ID );
		$course    = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course || $course->is_archived() || \RoosterLMS\Content\CourseVisibility::ORG_ONLY !== $course->visibility ) {
			return;
		}
		status_header( 403 );
		nocache_headers();
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		$title   = get_the_title( $post );
		$message = is_user_logged_in()
			? __( 'This course is open to the members of its organisation. Your account is not a member yet: ask your organisation for access.', 'rooster-lms' )
			: __( 'This course is open to the members of its organisation. Log in to see it.', 'rooster-lms' );
		if ( ! apply_filters( 'rooster_lms_restricted_course_exit', true ) ) {
			return;
		}
		wp_die(
			'<h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $message ) . '</p>',
			esc_html( $title ),
			array(
				'response'  => 403,
				'link_url'  => esc_url( is_user_logged_in() ? home_url( '/' ) : \RoosterLMS\Account\AccountUrls::login_url( (string) get_permalink( $post ) ) ),
				'link_text' => is_user_logged_in() ? esc_html__( 'Back to the home page', 'rooster-lms' ) : esc_html__( 'Log in', 'rooster-lms' ),
			)
		);
	}

	public function guess_404( $pre ) {
		if ( null !== $pre || ! self::context_applies() ) {
			return $pre;
		}
		$name = get_query_var( 'name' );
		if ( ! is_string( $name ) || '' === $name ) {
			return $pre;
		}
		$statuses  = array_values( array_filter( get_post_stati(), 'is_post_status_viewable' ) );
		$types     = array_values( array_filter( get_post_types( array( 'exclude_from_search' => false ) ), 'is_post_type_viewable' ) );
		$requested = get_query_var( 'post_type' );
		if ( is_array( $requested ) && array() !== $requested ) {
			$types = array_values( array_intersect( $requested, $types ) );
		} elseif ( is_string( $requested ) && '' !== $requested ) {
			$types = in_array( $requested, $types, true ) ? array( $requested ) : array();
		}
		if ( array() === $types || array() === $statuses || array() === array_intersect( $types, PostTypes::all() ) ) {
			return $pre;
		}
		global $wpdb;
		$strict = apply_filters( 'strict_redirect_guess_404_permalink', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter, applied as core applies it.
		$sql    = $strict
			? SqlPart::of( 'SELECT ID FROM %i WHERE post_name = %s', $wpdb->posts, $name )
			: SqlPart::of( 'SELECT ID FROM %i WHERE post_name LIKE %s', $wpdb->posts, $wpdb->esc_like( $name ) . '%' );
		$sql = $sql->add( SqlPart::of( ' AND post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ')', $types ) );
		if ( get_query_var( 'year' ) ) {
			$sql = $sql->add( SqlPart::of( ' AND YEAR(post_date) = %d', (int) get_query_var( 'year' ) ) );
		}
		if ( get_query_var( 'monthnum' ) ) {
			$sql = $sql->add( SqlPart::of( ' AND MONTH(post_date) = %d', (int) get_query_var( 'monthnum' ) ) );
		}
		if ( get_query_var( 'day' ) ) {
			$sql = $sql->add( SqlPart::of( ' AND DAYOFMONTH(post_date) = %d', (int) get_query_var( 'day' ) ) );
		}
		$sql = $sql->add( SqlPart::of( ' AND post_status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')', $statuses ) );
		$sql = $sql->add( Services::visibility()->posts_where( self::viewer( get_current_user_id() ), $wpdb->posts, false ) );
		$post_id = (int) Db::value( $sql );
		if ( $post_id <= 0 ) {
			return false;
		}
		$feed = get_query_var( 'feed' );
		if ( is_string( $feed ) && '' !== $feed ) {
			return get_post_comments_feed_link( $post_id, $feed );
		}
		if ( (int) get_query_var( 'page' ) > 1 ) {
			return trailingslashit( (string) get_permalink( $post_id ) ) . user_trailingslashit( (string) (int) get_query_var( 'page' ), 'single_paged' );
		}
		return get_permalink( $post_id );
	}

	public function canonical_redirect( $redirect_url, $requested_url = '' ) {
		unset( $requested_url );
		if ( ! is_string( $redirect_url ) || '' === $redirect_url || ! self::context_applies() || RouteContext::course_id() > 0 ) {
			return $redirect_url;
		}
		$post_id = 0;
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $var ) {
			$value = get_query_var( $var );
			if ( is_numeric( $value ) && (int) $value > 0 ) {
				$post_id = (int) $value;
				break;
			}
		}
		if ( $post_id <= 0 || ! in_array( get_post_type( $post_id ), PostTypes::all(), true ) ) {
			return $redirect_url;
		}
		return self::listable( $post_id ) ? $redirect_url : false;
	}

	public function old_slug_post_id( $post_id ) {
		if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 || ! self::context_applies() || ! in_array( get_post_type( (int) $post_id ), PostTypes::all(), true ) ) {
			return $post_id;
		}
		return self::listable( (int) $post_id ) ? $post_id : 0;
	}

	private static function listable( int $post_id ): bool {
		global $wpdb;
		$fragment = Services::visibility()->posts_where( self::viewer( get_current_user_id() ), $wpdb->posts, false );
		if ( $fragment->is_empty() ) {
			return true;
		}
		return null !== Db::value( SqlPart::of( 'SELECT ID FROM %i WHERE ID = %d', $wpdb->posts, $post_id )->add( $fragment ) );
	}

	private static function by_requested_id( \WP_Query $query ): bool {
		if ( ! $query->is_main_query() || RouteContext::course_id() > 0 ) {
			return false;
		}
		$id = (int) $query->get( 'p' ) > 0 || (int) $query->get( 'page_id' ) > 0;
		return $id && '' === (string) $query->get( 'name' ) && '' === (string) $query->get( 'pagename' );
	}

	public function settings_updated( $old_value, $value ): void {
		$before = Settings::sanitize( is_array( $old_value ) ? $old_value : array() );
		$after  = Settings::sanitize( is_array( $value ) ? $value : array() );
		self::bump_if_changed( $before, $after );
	}

	public function settings_added( $option, $value ): void {
		unset( $option );
		self::bump_if_changed( Settings::sanitize( array() ), Settings::sanitize( is_array( $value ) ? $value : array() ) );
	}

	private static function bump_if_changed( array $before, array $after ): void {
		foreach ( self::LISTING_SETTINGS as $key ) {
			if ( ( $before[ $key ] ?? null ) !== ( $after[ $key ] ?? null ) ) {
				Services::visibility()->forget();
				Services::visibility()->bump();
				return;
			}
		}
	}

	private static function context_applies(): bool {
		if ( self::in_background() ) {
			return false;
		}
		return ! is_admin() || wp_doing_ajax() || self::rest_request();
	}

	private static function admin_comment_lists_apply(): bool {
		return is_admin() && ! self::in_background() && ! current_user_can( 'edit_others_rooster_courses' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster post-type capability (Core\Capabilities).
	}

	private static function is_term_cache_priming( $args ): bool {
		return is_array( $args )
			&& ! empty( $args['object_ids'] )
			&& 'all_with_object_id' === ( $args['fields'] ?? '' )
			&& 'name' === ( $args['orderby'] ?? '' )
			&& false === ( $args['update_term_meta_cache'] ?? null );
	}

	private static function front_end(): bool {
		return ! is_admin() && ! self::rest_request() && ! self::in_background();
	}

	private static function rest_request(): bool {
		return wp_is_serving_rest_request();
	}

	private static function names_our_types( $post_type, ?array $ours = null ): bool {
		if ( null === $post_type || '' === $post_type || array() === $post_type || false === $post_type ) {
			return true;
		}
		$ours  = $ours ?? PostTypes::all();
		$types = is_array( $post_type ) ? $post_type : array( $post_type );
		foreach ( $types as $type ) {
			if ( ! is_string( $type ) ) {
				continue;
			}
			if ( 'any' === $type || in_array( $type, $ours, true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function viewer( int $user_id ): Viewer {
		return Services::visibility()->viewer( $user_id );
	}

	private static function comment_condition(): SqlPart {
		if ( ! self::context_applies() && ! self::admin_comment_lists_apply() ) {
			return SqlPart::of( '' );
		}
		$fragment = Services::visibility()->posts_where( self::viewer( get_current_user_id() ), 'rlcp', false );
		$fragment = $fragment->strip_prefix( ' AND ' );
		if ( '' === trim( $fragment->text() ) ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		$types = PostTypes::all();
		return SqlPart::of(
			'NOT EXISTS ( SELECT 1 FROM %i rlcp WHERE rlcp.ID = %i.comment_post_ID AND rlcp.post_type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') AND NOT ( ',
			array_merge( array( $wpdb->posts, $wpdb->comments ), $types )
		)->add( $fragment )->add( ' ) )' );
	}

	private static function category_counts( Viewer $viewer, array $terms, bool $pad ): array {
		$by_taxonomy = array();
		foreach ( $terms as $term ) {
			$taxonomy = CategoryTaxonomy::from_taxonomy( $term->taxonomy );
			if ( null === $taxonomy || ( CategoryTaxonomy::LESSON === $taxonomy && ! $viewer->lesson_staff ) ) {
				continue;
			}
			$by_taxonomy[ $taxonomy->value ][] = (int) $term->term_id;
		}
		$out = array();
		foreach ( $by_taxonomy as $value => $term_ids ) {
			$map = Services::category_repo()->ids_for_terms( $term_ids );
			if ( array() === $map ) {
				continue;
			}
			$counts = Services::category_counts()->for_viewer( $viewer, CategoryTaxonomy::from( $value ), array_values( array_unique( $map ) ) );
			foreach ( $map as $term_id => $category_id ) {
				if ( isset( $counts[ $category_id ] ) ) {
					$out[ $term_id ] = (int) $counts[ $category_id ][ $pad ? 'subtree' : 'direct' ];
				}
			}
		}
		return $out;
	}
}
