<?php

namespace RoosterLMS\Rest;

use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\TableDefinition;
use RoosterLMS\UI\TableQuery;
use RoosterLMS\UI\TableRegistry;
use RoosterLMS\UI\TableRequest;

defined( 'ABSPATH' ) || exit;

final class TablesController extends Controller {

	public const UNKNOWN = 'rooster_lms_unknown_table';

	public function register_routes(): void {
		$this->register_live();
		$this->register_rows();
		$this->route(
			'/tables/(?P<table>[a-z0-9._-]{3,64})',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'fragment' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'table'       => Args::schema(
							array(
								'description' => __( 'Table ID.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^[a-z0-9._-]{3,64}$',
								'required'    => true,
							)
						),
						'state'       => array(
							'description'       => __( 'Table state: page, per_page, orderby, order, search, filters, after, hash.', 'rooster-lms' ),
							'type'              => 'object',
							'default'           => array(),
							'validate_callback' => array( self::class, 'validate_state' ),
							'sanitize_callback' => array( self::class, 'sanitize_state' ),
						),
						'context'     => array(
							'description'       => __( 'Table context: names and positive integer IDs (org, quiz, course…).', 'rooster-lms' ),
							'type'              => 'object',
							'default'           => array(),
							'validate_callback' => array( self::class, 'validate_context' ),
							'sanitize_callback' => array( self::class, 'sanitize_context' ),
						),
						'known_total' => Args::schema(
							array(
								'description' => __( 'Total the client has for the same filters (skips the count).', 'rooster-lms' ),
								'type'        => array( 'integer', 'null' ),
								'minimum'     => 0,
								'default'     => null,
							)
						),
						'lang'        => Args::lang(),
						'kit'         => Args::schema(
							array(
								'description' => __( 'The page that asks is under the Rooster admin chrome: the head and the pager in the kit markup.', 'rooster-lms' ),
								'type'        => 'boolean',
								'default'     => false,
							)
						),
					),
				),
			)
		);
	}

	public const NOT_LIVE = 'rooster_lms_table_not_live';

	private function register_live(): void {
		$this->route(
			'/tables/(?P<table>[a-z0-9._-]{3,64})/live',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'live' ),
					'permission_callback' => array( $this, 'can_view_live' ),
					'args'                => array(
						'table'       => Args::schema(
							array(
								'description' => __( 'Table ID.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^[a-z0-9._-]{3,64}$',
								'required'    => true,
							)
						),
						'url'         => array(
							'description'       => __( 'Address of the page that shows the table (this site), with its view arguments.', 'rooster-lms' ),
							'type'              => 'string',
							'required'          => true,
							'maxLength'         => 2048,
							'validate_callback' => array( self::class, 'validate_url' ),
							'sanitize_callback' => 'esc_url_raw',
						),
						'search'      => Args::schema(
							array(
								'description' => __( 'Search term (sent in the body, never in a URL).', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => 200,
							)
						),
						'search_page' => Args::schema(
							array(
								'description' => __( 'Page of a search (the search pager).', 'rooster-lms' ),
								'type'        => 'integer',
								'default'     => 0,
								'minimum'     => 0,
								'maximum'     => 1000000,
							)
						),
						'token'       => Args::schema(
							array(
								'description' => __( 'Count token of the page (reuses its counts while the filters are unchanged).', 'rooster-lms' ),
								'type'        => 'string',
								'default'     => '',
								'maxLength'   => 1024,
							)
						),
						'frame'       => Args::schema(
							array(
								'description' => __( 'Number of the table frame on the page (its element ID).', 'rooster-lms' ),
								'type'        => 'integer',
								'default'     => 0,
								'minimum'     => 0,
								'maximum'     => 10000,
							)
						),
						'context'     => array(
							'description'       => __( 'Table context: names and positive integer IDs (org …).', 'rooster-lms' ),
							'type'              => 'object',
							'default'           => array(),
							'validate_callback' => array( self::class, 'validate_context' ),
							'sanitize_callback' => array( self::class, 'sanitize_context' ),
						),
						'attrs'       => array(
							'description'       => __( 'Host attributes from the page: names and non-negative integers.', 'rooster-lms' ),
							'type'              => 'object',
							'default'           => array(),
							'validate_callback' => array( self::class, 'validate_context' ),
							'sanitize_callback' => array( self::class, 'sanitize_attrs' ),
						),
						'lang'        => Args::lang(),
					),
				),
			)
		);
	}

	private function register_rows(): void {
		$text = static fn( string $description, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'default'     => '',
				'maxLength'   => $max,
			)
		);
		$this->route(
			'/tables/(?P<table>[a-z0-9._-]{3,64})/rows',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rows' ),
					'permission_callback' => array( $this, 'can_view_rows' ),
					'args'                => array(
						'table'    => Args::schema(
							array(
								'description' => __( 'Table ID.', 'rooster-lms' ),
								'type'        => 'string',
								'pattern'     => '^[a-z0-9._-]{3,64}$',
								'required'    => true,
							)
						),
						'ctx'      => $text( __( 'Table context as JSON: names and positive integer IDs (org, quiz, course…).', 'rooster-lms' ), 512 ),
						'fixed'    => $text( __( 'Filters the page fixes (its views) as JSON: key => value.', 'rooster-lms' ), 1024 ),
						'form'     => $text( __( 'The id of the bulk form the rows\' boxes belong to.', 'rooster-lms' ), 80 ),
						'page'     => Args::schema(
							array(
								'description' => __( 'Page.', 'rooster-lms' ),
								'type'        => 'integer',
								'default'     => 1,
								'minimum'     => 1,
								'maximum'     => 1000000,
							)
						),
						'per_page' => Args::schema(
							array(
								'description' => __( 'Rows a page.', 'rooster-lms' ),
								'type'        => 'integer',
								'default'     => 0,
								'minimum'     => 0,
								'maximum'     => 1000,
							)
						),
						'orderby'  => $text( __( 'Column the rows are ordered by.', 'rooster-lms' ), 64 ),
						'order'    => $text( __( 'asc or desc.', 'rooster-lms' ), 4 ),
						'search'   => $text( __( 'Search term.', 'rooster-lms' ), 200 ),
						'params'   => array(
							'description'       => __( 'The filters: key => a value or a list of values.', 'rooster-lms' ),
							'type'              => 'object',
							'default'           => array(),
							'validate_callback' => array( self::class, 'validate_params' ),
							'sanitize_callback' => array( self::class, 'sanitize_state' ),
						),
						'context'  => $text( __( 'Where the table is shown: admin.', 'rooster-lms' ), 16 ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
	}

	public function can_view_rows( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$definition = self::rows_definition( $request );
		if ( null === $definition ) {
			return new \WP_Error( self::UNKNOWN, __( 'That table does not exist.', 'rooster-lms' ), array( 'status' => 404 ) );
		}
		return $definition->can_view( $user, $definition->context() ) ? true : Errors::forbidden();
	}

	public function rows( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$definition = self::rows_definition( $request );
				if ( null === $definition || ! function_exists( 'rooster_admin_builders' ) || ! rooster_admin_builders() ) {
					return new \WP_Error( self::UNKNOWN, __( 'That table does not exist.', 'rooster-lms' ), array( 'status' => 404 ) );
				}
				$fixed  = json_decode( self::str( $request, 'fixed' ), true );
				$params = $request->get_param( 'params' );
				return self::no_store(
					\RoosterLMS\UI\LibraryTable::answer(
						$definition,
						array(
							'page'     => (int) $request->get_param( 'page' ),
							'per_page' => (int) $request->get_param( 'per_page' ),
							'orderby'  => self::str( $request, 'orderby' ),
							'order'    => self::str( $request, 'order' ),
							'search'   => self::str( $request, 'search' ),
							'params'   => is_array( $params ) ? $params : array(),
							'fixed'    => is_array( $fixed ) ? array_filter( $fixed, 'is_scalar' ) : array(),
							'form'     => self::str( $request, 'form' ),
						)
					)
				);
			}
		);
	}

	private static function rows_definition( \WP_REST_Request $request ): ?TableDefinition {
		$context    = json_decode( self::str( $request, 'ctx' ), true );
		$definition = TableRegistry::get( self::str( $request, 'table' ), is_array( $context ) ? TableDefinition::clean_context( $context ) : array() );
		if ( null !== $definition ) {
			\RoosterLMS\I18n\Format::admin_dates( 0 === strpos( $definition->id(), 'admin.' ) ? true : null );
			\RoosterLMS\UI\Ui::admin_fragment( true );
		}
		return $definition;
	}

	public static function validate_params( $value, $request, $param ) {
		unset( $request );
		$ok = is_array( $value ) && strlen( (string) wp_json_encode( $value ) ) <= 4096;
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			$ok = $ok && ( is_scalar( $item ) || ( is_array( $item ) && array() === array_filter( $item, static fn( $v ): bool => ! is_scalar( $v ) ) ) );
		}
		/* translators: %s: parameter name. */
		return $ok ? true : new \WP_Error( 'rest_invalid_param', sprintf( __( 'Invalid parameter(s): %s', 'rooster-lms' ), $param ), array( 'status' => 400 ) );
	}

	public function can_view_live( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$definition = self::definition( $request );
		if ( null === $definition || 'router' !== $definition->mode() ) {
			return new \WP_Error( self::NOT_LIVE, __( 'That table does not exist.', 'rooster-lms' ), array( 'status' => 404 ) );
		}
		$attrs = $request->get_param( 'attrs' );
		$bound = is_array( $attrs ) ? (int) ( $attrs['org_id'] ?? 0 ) : 0;
		if ( $bound > 0 && $bound !== (int) ( $definition->context()['org'] ?? 0 ) ) {
			return Errors::forbidden();
		}
		return $definition->can_view( $user, $definition->context() ) ? true : Errors::forbidden();
	}

	public function live( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$definition = self::definition( $request );
				if ( null === $definition ) {
					return new \WP_Error( self::NOT_LIVE, __( 'That table does not exist.', 'rooster-lms' ), array( 'status' => 404 ) );
				}
				$parts = wp_parse_url( self::str( $request, 'url' ) );
				$path  = is_array( $parts ) && isset( $parts['path'] ) ? (string) $parts['path'] : '/';
				$get   = array();
				if ( is_array( $parts ) && isset( $parts['query'] ) ) {
					wp_parse_str( (string) $parts['query'], $get );
				}
				$post   = array();
				$search = trim( sanitize_text_field( self::str( $request, 'search' ) ) );
				if ( '' !== $search ) {
					$post['rl_search'] = mb_substr( $search, 0, TableQuery::SEARCH_MAX );
					$page              = (int) $request->get_param( 'search_page' );
					if ( $page > 0 ) {
						$post['rl_page'] = (string) $page;
					}
				}
				$attrs = $request->get_param( 'attrs' );
				$token = self::str( $request, 'token' );
				$frame = (int) $request->get_param( 'frame' );
				$out   = TableRequest::simulate(
					$get,
					$path,
					$post,
					static function () use ( $definition, $attrs, $token, $frame ) {
						if ( $frame > 0 ) {
							DataTable::number_frames_from( $frame );
						}
						return $definition->live_host( is_array( $attrs ) ? $attrs : array(), $token );
					}
				);
				if ( null === $out ) {
					return new \WP_Error( self::NOT_LIVE, __( 'That table does not exist.', 'rooster-lms' ), array( 'status' => 404 ) );
				}
				return self::no_store(
					array(
						'html'   => (string) $out['html'],
						'reload' => (bool) $out['reload'],
					)
				);
			}
		);
	}

	public static function validate_url( $value, $request, $param ) {
		unset( $request );
		$ok = false;
		if ( is_string( $value ) && strlen( $value ) <= 2048 ) {
			$url  = wp_parse_url( $value );
			$home = wp_parse_url( home_url() );
			$ok   = is_array( $url ) && is_array( $home ) && isset( $url['scheme'], $url['host'], $home['host'] )
				&& in_array( strtolower( $url['scheme'] ), array( 'http', 'https' ), true )
				&& strtolower( $url['host'] ) === strtolower( $home['host'] );
		}
		/* translators: %s: parameter name. */
		return $ok ? true : new \WP_Error( 'rest_invalid_param', sprintf( __( 'Invalid parameter(s): %s', 'rooster-lms' ), $param ), array( 'status' => 400 ) );
	}

	public static function sanitize_attrs( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $key => $number ) {
			$key = sanitize_key( (string) $key );
			if ( '' !== $key && is_numeric( $number ) && count( $out ) < 8 ) {
				$out[ $key ] = max( 0, (int) $number );
			}
		}
		return $out;
	}

	private static function definition( \WP_REST_Request $request ): ?TableDefinition {
		$context    = $request->get_param( 'context' );
		$definition = TableRegistry::get( self::str( $request, 'table' ), is_array( $context ) ? TableDefinition::clean_context( $context ) : array() );
		if ( null !== $definition ) {
			\RoosterLMS\I18n\Format::admin_dates( 0 === strpos( $definition->id(), 'admin.' ) ? true : null );
			\RoosterLMS\UI\Ui::admin_fragment( 0 === strpos( $definition->id(), 'admin.' ) || (bool) $request->get_param( 'kit' ) );
		}
		return $definition;
	}

	public function can_view( \WP_REST_Request $request ) {
		$user = self::user();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$definition = self::definition( $request );
		if ( null === $definition ) {
			return new \WP_Error( self::UNKNOWN, __( 'That table does not exist.', 'rooster-lms' ), array( 'status' => 404 ) );
		}
		return $definition->can_view( $user, $definition->context() ) ? true : Errors::forbidden();
	}

	public function fragment( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$definition = self::definition( $request );
				if ( null === $definition ) {
					return new \WP_Error( self::UNKNOWN, __( 'That table does not exist.', 'rooster-lms' ), array( 'status' => 404 ) );
				}
				$state = $request->get_param( 'state' );
				$known = $request->get_param( 'known_total' );
				$query = TableQuery::from_state( $definition, is_array( $state ) ? $state : array(), $definition->context(), is_numeric( $known ) ? (int) $known : null );
				return self::no_store( DataTable::fragment( $definition, $query ) );
			}
		);
	}

	public static function validate_state( $value, $request, $param ) {
		unset( $request );
		$ok = is_array( $value ) && strlen( (string) wp_json_encode( $value ) ) <= 4096;
		if ( $ok ) {
			foreach ( $value as $key => $item ) {
				if ( 'filters' === $key ) {
					$ok = $ok && ( is_array( $item ) || null === $item );
					foreach ( is_array( $item ) ? $item : array() as $filter ) {
						$ok = $ok && ( is_scalar( $filter ) || null === $filter || ( is_array( $filter ) && array() === array_filter( $filter, static fn( $v ): bool => ! is_scalar( $v ) ) ) );
					}
				} else {
					$ok = $ok && ( is_scalar( $item ) || null === $item );
				}
			}
		}
		/* translators: %s: parameter name. */
		return $ok ? true : new \WP_Error( 'rest_invalid_param', sprintf( __( 'Invalid parameter(s): %s', 'rooster-lms' ), $param ), array( 'status' => 400 ) );
	}

	public static function sanitize_state( $value ): array {
		return is_array( $value ) ? $value : array();
	}

	public static function validate_context( $value, $request, $param ) {
		unset( $request );
		$ok = is_array( $value ) && count( $value ) <= 8;
		foreach ( is_array( $value ) ? $value : array() as $key => $id ) {
			$ok = $ok && is_string( $key ) && 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $key ) && is_numeric( $id ) && (int) $id >= 0;
		}
		/* translators: %s: parameter name. */
		return $ok ? true : new \WP_Error( 'rest_invalid_param', sprintf( __( 'Invalid parameter(s): %s', 'rooster-lms' ), $param ), array( 'status' => 400 ) );
	}

	public static function sanitize_context( $value ): array {
		return is_array( $value ) ? TableDefinition::clean_context( $value ) : array();
	}
}
