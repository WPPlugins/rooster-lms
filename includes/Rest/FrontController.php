<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Content\CourseCatalogue;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class FrontController extends Controller {

	public const LOGIN_ACTION = 'rooster_lms_login';

	public const MAX_SUGGESTIONS = 10;

	public function register_routes(): void {
		$this->route(
			'/course-suggestions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'suggestions' ),
					'permission_callback' => array( $this, 'suggestions_reader' ),
					'args'                => array(
						'q'     => array_merge(
							Args::schema(
								array(
									'description' => __( 'The words typed (2 to 100 characters).', 'rooster-lms' ),
									'type'        => 'string',
									'required'    => true,
									'minLength'   => 2,
									'maxLength'   => 100,
								)
							),
							array( 'sanitize_callback' => array( Args::class, 'sanitize_text' ) )
						),
						'limit' => Args::schema(
							array(
								'description' => __( 'Most suggestions (1 to 10).', 'rooster-lms' ),
								'type'        => 'integer',
								'default'     => 5,
								'minimum'     => 1,
								'maximum'     => self::MAX_SUGGESTIONS,
							)
						),
						'lang'  => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/session',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'session' ),
					'permission_callback' => array( $this, 'anyone' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'login' ),
					'permission_callback' => array( $this, 'anyone' ),
					'args'                => array(
						'log'         => Args::schema(
							array(
								'description' => __( 'Username or e-mail address.', 'rooster-lms' ),
								'type'        => 'string',
								'required'    => true,
								'maxLength'   => 200,
							)
						),
						'pwd'         => array(
							'description'       => __( 'Password (sent as typed).', 'rooster-lms' ),
							'type'              => 'string',
							'required'          => true,
							'maxLength'         => 4096,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => array( self::class, 'raw_string' ),
						),
						'rememberme'  => Args::boolean( __( 'Keep me logged in.', 'rooster-lms' ), false ),
						'redirect_to' => Args::schema(
							array(
								'description' => __( 'The page to open after logging in (this site only).', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => 2000,
							)
						),
						'nonce'       => Args::schema(
							array(
								'description' => __( 'The nonce from GET /session.', 'rooster-lms' ),
								'type'        => 'string',
								'required'    => true,
								'maxLength'   => 64,
							)
						),
						'lang'        => Args::lang(),
					),
				),
			)
		);
	}

	public function anyone( \WP_REST_Request $request ): bool {
		unset( $request );
		return true;
	}

	public static function raw_string( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	public function suggestions_reader( \WP_REST_Request $request ) {
		unset( $request );
		return get_current_user_id() > 0 || ! \RoosterLMS\Core\Settings::get( 'private_catalogue' ) ? true : Errors::not_logged_in();
	}

	public function suggestions( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$limit = max( 1, min( self::MAX_SUGGESTIONS, self::int( $request, 'limit' ) ) );
				$args  = array(
					'post_type'           => PostTypes::COURSE,
					'post_status'         => 'publish',
					's'                   => self::str( $request, 'q' ),
					'posts_per_page'      => $limit,
					'no_found_rows'       => true,
					'ignore_sticky_posts' => true,
					'orderby'             => 'relevance',
				);
				if ( Settings::get( 'search_all_languages' ) ) {
					$ids  = CourseCatalogue::posts_matching_any_language( self::str( $request, 'q' ), 4 * $limit );
					$args = array(
						's'        => '',
						'post__in' => array() === $ids ? array( 0 ) : $ids,
						'orderby'  => 'post__in',
					) + $args;
				}
				$query = new \WP_Query( $args );
				$posts = array_values( array_filter( $query->posts, static fn( $p ): bool => $p instanceof \WP_Post ) );
				if ( array() !== $posts ) {
					update_post_thumbnail_cache( $query );
				}
				$items = array();
				foreach ( $posts as $post ) {
					$image   = get_the_post_thumbnail_url( $post, 'thumbnail' );
					$items[] = array(
						'id'    => (int) $post->ID,
						'title' => Services::posts()->title( (int) $post->ID ),
						'url'   => Services::posts()->permalink( (int) $post->ID ),
						'image' => is_string( $image ) ? $image : '',
					);
				}
				$response = new \WP_REST_Response( array( 'items' => $items ), 200 );
				$response->header( 'Cache-Control', get_current_user_id() > 0 ? 'no-store, private, max-age=0' : 'public, max-age=60' );
				return $response;
			}
		);
	}

	public function session( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );
		if ( get_current_user_id() > 0 ) {
			return self::no_store( array( 'loggedIn' => true ) );
		}
		return self::no_store(
			array(
				'loggedIn' => false,
				'nonce'    => wp_create_nonce( self::LOGIN_ACTION ),
			)
		);
	}

	public function login( \WP_REST_Request $request ) {
		$home = wp_parse_url( home_url() );
		$from = $request->get_header( 'origin' );
		if ( is_string( $from ) && '' !== $from && strtolower( (string) wp_parse_url( $from, PHP_URL_HOST ) ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return new \WP_Error( 'rooster_lms_login_origin', __( 'Log in from this site.', 'rooster-lms' ), array( 'status' => 403 ) );
		}
		$nonce = $request->get_param( 'nonce' );
		$nonce = is_string( $nonce ) ? sanitize_text_field( $nonce ) : '';
		if ( ! wp_verify_nonce( $nonce, self::LOGIN_ACTION ) ) {
			return new \WP_Error( 'rooster_lms_login_nonce', __( 'The login form expired. Try again.', 'rooster-lms' ), array( 'status' => 403 ) );
		}
		$redirect = wp_validate_redirect( esc_url_raw( (string) $request->get_param( 'redirect_to' ) ), home_url( '/' ) );
		if ( get_current_user_id() > 0 ) {
			return self::no_store( array( 'redirect' => $redirect ) );
		}
		$log = trim( (string) $request->get_param( 'log' ) );
		$pwd = (string) $request->get_param( 'pwd' );
		if ( '' === $log || '' === $pwd ) {
			return new \WP_Error( 'rooster_lms_login_failed', __( 'Enter your username or e-mail address and your password.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		$user = wp_signon(
			array(
				'user_login'    => $log,
				'user_password' => $pwd,
				'remember'      => (bool) $request->get_param( 'rememberme' ),
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			return new \WP_Error( 'rooster_lms_login_failed', __( 'The username, e-mail address or password is not correct.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		$redirect = apply_filters( 'login_redirect', $redirect, $redirect, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		$redirect = wp_validate_redirect( is_string( $redirect ) ? $redirect : '', home_url( '/' ) );
		return self::no_store( array( 'redirect' => $redirect ) );
	}
}
