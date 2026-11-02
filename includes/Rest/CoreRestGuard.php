<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Categories\Category;
use RoosterLMS\Categories\CategoryTaxonomy;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

final class CoreRestGuard {

	public const ONE_PER_UNIT = 'rooster_lms_one_per_unit';

	private static bool $registered = false;

	private static ?\WeakMap $counts = null;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rest_prepare_' . PostTypes::LESSON, array( self::class, 'guard' ), 10, 3 );
		add_filter( 'rest_prepare_' . PostTypes::QUIZ, array( self::class, 'guard' ), 10, 3 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'single_item' ), 10, 3 );
		add_filter( 'rest_prepare_' . Taxonomies::COURSE_CATEGORY, array( self::class, 'term_count' ), 10, 3 );
		add_filter( 'rest_prepare_' . Taxonomies::LESSON_CATEGORY, array( self::class, 'term_count' ), 10, 3 );
		add_filter( 'rest_prepare_' . Taxonomies::COURSE_TAG, array( self::class, 'tag_count' ), 10, 3 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'post_parameters' ), 10, 3 );
		add_filter( 'rest_' . PostTypes::LESSON . '_query', array( self::class, 'one_per_unit_query' ), 10, 2 );
		add_filter( 'rest_' . PostTypes::QUIZ . '_query', array( self::class, 'one_per_unit_query' ), 10, 2 );
		add_filter( 'the_posts', array( self::class, 'one_per_unit' ), 20, 2 );
	}

	public static function one_per_unit_query( $args, $request = null ) {
		if ( is_array( $args ) && $request instanceof \WP_REST_Request && 'edit' === $request->get_param( 'context' ) ) {
			$args[ self::ONE_PER_UNIT ] = true;
		}
		return $args;
	}

	public static function one_per_unit( $posts, $query = null ) {
		if ( ! is_array( $posts ) || array() === $posts || ! $query instanceof \WP_Query || true !== $query->get( self::ONE_PER_UNIT ) ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$ids[] = (int) $post->ID;
			}
		}
		$units = array() === $ids ? array() : Services::unit_repo()->ids_for_posts( $ids );
		if ( array() === $units ) {
			return $posts;
		}
		$lang   = Names::admin_language();
		$chosen = Services::posts()->for_objects( ObjectType::UNIT, array_values( array_unique( $units ) ), '' !== $lang ? $lang : Names::display_language() );
		$seen   = array();
		$out    = array();
		foreach ( $posts as $post ) {
			$unit = $post instanceof \WP_Post ? ( $units[ (int) $post->ID ] ?? 0 ) : 0;
			if ( $unit <= 0 ) {
				$out[] = $post;
				continue;
			}
			if ( isset( $seen[ $unit ] ) ) {
				continue;
			}
			$seen[ $unit ] = true;
			$pick          = (int) ( $chosen[ $unit ] ?? 0 );
			$swap          = $pick > 0 && $pick !== (int) $post->ID && current_user_can( 'edit_post', $pick ) ? get_post( $pick ) : null;
			$out[]         = $swap instanceof \WP_Post && $swap->post_type === $post->post_type ? $swap : $post;
		}
		return $out;
	}

	public static function single_item( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		$match = self::single_target( $handler, $request );
		if ( null === $match ) {
			return $response;
		}
		list( $post_type, $post_id ) = $match;
		if ( get_current_user_id() <= 0 && Settings::get( 'private_catalogue' ) ) {
			return Errors::not_logged_in();
		}
		if ( PostTypes::COURSE === $post_type && self::course_post_hidden( $post_id ) ) {
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'rooster-lms' ), array( 'status' => 404 ) );
		}
		return $response;
	}

	public static function post_parameters( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		$callback   = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		$controller = is_array( $callback ) ? ( $callback[0] ?? null ) : null;
		if ( ! is_object( $controller ) || 'get_items' !== ( $callback[1] ?? '' ) ) {
			return $response;
		}
		if ( $controller instanceof \WP_REST_Terms_Controller ) {
			$post_id = is_scalar( $request['post'] ) ? (int) $request['post'] : 0;
			if ( $post_id > 0 && self::post_hidden( $post_id ) ) {
				return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			return $response;
		}
		$param = $controller instanceof \WP_REST_Comments_Controller ? 'post' : ( $controller instanceof \WP_REST_Attachments_Controller ? 'parent' : '' );
		if ( '' === $param || null === $request[ $param ] ) {
			return $response;
		}
		$ids     = array_map( 'intval', (array) $request[ $param ] );
		$changed = false;
		foreach ( $ids as $i => $post_id ) {
			if ( $post_id > 0 && self::post_hidden( $post_id ) ) {
				$ids[ $i ] = PHP_INT_MAX;
				$changed   = true;
			}
		}
		if ( $changed ) {
			$request->set_param( $param, $ids );
		}
		return $response;
	}

	private static function post_hidden( int $post_id ): bool {
		$type = get_post_type( $post_id );
		if ( ! in_array( $type, array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ ), true ) ) {
			return false;
		}
		if ( get_current_user_id() <= 0 && Settings::get( 'private_catalogue' ) ) {
			return true;
		}
		return PostTypes::COURSE === $type && self::course_post_hidden( $post_id );
	}

	private static function course_post_hidden( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || PostTypes::COURSE !== $post->post_type || current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		$visibility = Services::visibility();
		return ! $visibility->can_open_course_post( $visibility->viewer( get_current_user_id() ), $post_id );
	}

	public static function tag_count( $response, $term, $request = null ) {
		unset( $request );
		if ( ! $response instanceof \WP_REST_Response || ! $term instanceof \WP_Term || Taxonomies::COURSE_TAG !== $term->taxonomy ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! array_key_exists( 'count', $data ) ) {
			return $response;
		}
		$viewer = Services::visibility()->viewer( get_current_user_id() );
		if ( $viewer->course_staff && ! $viewer->guest_hidden ) {
			return $response;
		}
		unset( $data['count'] );
		$response->set_data( $data );
		return $response;
	}

	public static function term_count( $response, $term, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $term instanceof \WP_Term ) {
			return $response;
		}
		$taxonomy = CategoryTaxonomy::from_taxonomy( (string) $term->taxonomy );
		$data     = $response->get_data();
		if ( null === $taxonomy || ! is_array( $data ) || ! array_key_exists( 'count', $data ) ) {
			return $response;
		}
		if ( current_user_can( CategoriesController::MANAGE_CAP ) ) {
			return $response;
		}
		$shown = CategoryTaxonomy::LESSON === $taxonomy
			? current_user_can( 'edit_others_rooster_lessons' ) // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Rooster post-type capability (Core\Capabilities).
			: ! Services::visibility()->viewer( get_current_user_id() )->guest_hidden;
		if ( $shown ) {
			$data['count'] = self::direct_count( $taxonomy, (int) $term->term_id, $request instanceof \WP_REST_Request ? $request : null );
		} else {
			unset( $data['count'] );
		}
		$response->set_data( $data );
		return $response;
	}

	private static function direct_count( CategoryTaxonomy $taxonomy, int $term_id, ?\WP_REST_Request $request ): int {
		if ( null === self::$counts ) {
			self::$counts = new \WeakMap();
		}
		$memo  = null === $request ? null : ( self::$counts[ $request ] ?? null );
		$entry = is_array( $memo ) ? ( $memo[ $taxonomy->value ] ?? null ) : null;
		if ( is_array( $entry ) && ( $entry['all'] || array_key_exists( $term_id, $entry['terms'] ) ) ) {
			return (int) ( $entry['terms'][ $term_id ] ?? 0 );
		}
		$repo = Services::category_repo();
		$all  = null !== $request && ! array_key_exists( 'id', $request->get_url_params() );
		if ( $all ) {
			$ids     = array_map( static fn( Category $category ): int => $category->id, $repo->tree( $taxonomy ) );
			$by_term = array();
			foreach ( $repo->terms_of( $ids ) as $category_id => $langs ) {
				foreach ( $langs as $mapped_term ) {
					$by_term[ (int) $mapped_term ] = (int) $category_id;
				}
			}
		} else {
			$by_term = $repo->ids_for_terms( array( $term_id ) );
		}
		$counts = array() === $by_term ? array() : Services::category_counts()->for_viewer(
			Services::visibility()->viewer( get_current_user_id() ),
			$taxonomy,
			array_values( array_unique( $by_term ) )
		);
		$terms  = array();
		foreach ( $by_term as $mapped_term => $category_id ) {
			$terms[ (int) $mapped_term ] = (int) ( $counts[ $category_id ]['direct'] ?? 0 );
		}
		$terms[ $term_id ] = $terms[ $term_id ] ?? 0;
		if ( null !== $request ) {
			$memo                     = is_array( $memo ) ? $memo : array();
			$memo[ $taxonomy->value ] = array(
				'all'   => $all || ( is_array( $entry ) && $entry['all'] ),
				'terms' => $terms + ( is_array( $entry ) ? $entry['terms'] : array() ),
			);
			self::$counts[ $request ] = $memo;
		}
		return $terms[ $term_id ];
	}

	private static function single_target( $handler, \WP_REST_Request $request ): ?array {
		$ours     = array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ );
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof \WP_REST_Posts_Controller && 'get_item' === ( $callback[1] ?? '' ) ) {
			$schema = $callback[0]->get_item_schema();
			$type   = is_array( $schema ) ? (string) ( $schema['title'] ?? '' ) : '';
			$id     = is_scalar( $request['id'] ) ? (int) $request['id'] : 0;
			return in_array( $type, $ours, true ) && $id > 0 ? array( $type, $id ) : null;
		}
		if ( 1 !== preg_match( '#^/(.+)/(\d+)/?$#', (string) $request->get_route(), $m ) ) {
			return null;
		}
		foreach ( $ours as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( null === $object ) {
				continue;
			}
			$base      = is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $post_type;
			$namespace = is_string( $object->rest_namespace ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2';
			if ( strtolower( trim( $namespace, '/' ) . '/' . $base ) === strtolower( $m[1] ) ) {
				return array( $post_type, (int) $m[2] );
			}
		}
		return null;
	}

	public static function guard( $response, $post, $request ) {
		unset( $request );
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post ) {
			return $response;
		}
		if ( ! in_array( $post->post_type, array( PostTypes::LESSON, PostTypes::QUIZ ), true ) ) {
			return $response;
		}
		$post_id = (int) $post->ID;
		if ( current_user_can( 'edit_post', $post_id ) ) {
			return $response;
		}
		Services::courses()->resolve_unit_post( $post_id );
		if ( Services::gate()->can_open_post( get_current_user_id(), $post_id )->allowed ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( isset( $data['content'] ) && is_array( $data['content'] ) ) {
			$data['content']['rendered']  = '';
			$data['content']['protected'] = true;
			if ( array_key_exists( 'raw', $data['content'] ) ) {
				$data['content']['raw'] = '';
			}
		}
		if ( isset( $data['excerpt'] ) && is_array( $data['excerpt'] ) && ! has_excerpt( $post ) ) {
			$data['excerpt']['rendered'] = '';
			if ( array_key_exists( 'raw', $data['excerpt'] ) ) {
				$data['excerpt']['raw'] = '';
			}
		}
		$response->set_data( $data );
		return $response;
	}
}
