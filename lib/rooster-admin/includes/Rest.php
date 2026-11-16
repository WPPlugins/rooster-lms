<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public const MAX_PANELS = 40;

	public const NAMESPACE = 'rooster-admin/v1';

	public const ROUTE = '/prefs';

	private const MAX_HINTS = 50;

	private static bool $registered = false;

	private static $server = null;

	public static function routes(): void {
		$server = $GLOBALS['wp_rest_server'] ?? null;
		if ( self::$registered && $server === self::$server ) {
			return;
		}
		self::$registered = true;
		self::$server     = $server;
		$args             = array(
			'key'     => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array_keys( Prefs::KEYS ),
			),
			'product' => array(
				'type'    => 'string',
				'pattern' => '^[a-z0-9][a-z0-9_-]{0,39}$',
			),
			'board'   => array(
				'type'    => 'string',
				'pattern' => '^[a-z0-9][a-z0-9_./-]{0,119}$',
			),
			'table'   => array(
				'type'    => 'string',
				'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,119}$',
			),
			'panel'   => array(
				'type'    => 'string',
				'pattern' => '^[a-z0-9][a-z0-9_-]{0,39}$',
			),
			'layout'  => array(
				'type'    => 'string',
				'pattern' => '^[a-z0-9][a-z0-9_-]{0,39}$',
			),
		);
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'set' ),
					'permission_callback' => array( self::class, 'permission' ),
					'args'                => $args + array(
						'value' => array(
							'type'     => array( 'string', 'array', 'object' ),
							'required' => true,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'remove' ),
					'permission_callback' => array( self::class, 'permission' ),
					'args'                => $args,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/feedback',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'feedback' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'product'   => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-z0-9][a-z0-9_-]{0,39}$',
					),
					'message'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'category'  => array(
						'type'    => 'string',
						'default' => 'other',
					),
					'rating'    => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
						'maximum' => 5,
					),
					'anonymous' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'email'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'screen'    => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	public static function feedback( \WP_REST_Request $request ) {
		$registry = Library::ensure_registry();
		$input    = array();
		foreach ( array( 'message', 'category', 'rating', 'anonymous', 'email', 'screen' ) as $field ) {
			$input[ $field ] = $request->get_param( $field );
		}
		$result = Feedback::submit( $registry, (string) $request['product'], $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public static function reset(): void {
		self::$registered = false;
		self::$server     = null;
	}

	public static function permission(): bool {
		return is_user_logged_in() && current_user_can( 'read' );
	}

	public static function set( \WP_REST_Request $request ) {
		$result = self::save( (string) $request['key'], (string) $request['product'], $request['value'], self::item( $request ) );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	private static function item( \WP_REST_Request $request ): string {
		$key = (string) $request['key'];
		if ( Prefs::WINDOWS === $key ) {
			return (string) $request['layout'];
		}
		return (string) ( Prefs::TABLES === $key || Prefs::TEXT_SIZES === $key ? $request['table'] : ( Prefs::PANEL_STATE === $key ? $request['panel'] : $request['board'] ) );
	}

	public static function remove( \WP_REST_Request $request ) {
		$result = self::save( (string) $request['key'], (string) $request['product'], null, self::item( $request ) );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	public static function save( string $key, string $product, $value, string $board = '' ) {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return new \WP_Error( 'rooster_admin_forbidden', __( 'You must be signed in.', 'rooster-lms' ), array( 'status' => 401 ) );
		}
		$key     = sanitize_key( $key );
		$product = sanitize_key( $product );
		if ( ! isset( Prefs::KEYS[ $key ] ) ) {
			return new \WP_Error( 'rooster_admin_key', __( 'Unknown preference.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		$registry = Library::ensure_registry();
		$per      = Prefs::KEYS[ $key ];
		$def      = $per ? $registry->product( $product ) : null;
		if ( $per && null === $def ) {
			return new \WP_Error( 'rooster_admin_product', __( 'Unknown product.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		if ( null !== $value ) {
			if ( strlen( (string) wp_json_encode( $value ) ) > ( Prefs::BOARDS === $key ? Board::VALUE_BYTES : Prefs::MAX_BYTES ) ) {
				return new \WP_Error( 'rooster_admin_value', __( 'The value is too large.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			$value = self::clean( $registry, $key, $value, $def );
			if ( null === $value ) {
				return new \WP_Error( 'rooster_admin_value', __( 'The value is not acceptable.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
		}
		if ( Prefs::BOARDS === $key ) {
			if ( 1 !== preg_match( Board::KEY_PATTERN, $board ) ) {
				return new \WP_Error( 'rooster_admin_board', __( 'Unknown board.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			$layout = $value;
			$boards = Board::store( Prefs::get( $user, Prefs::BOARDS, $product, array() ), $board, $layout );
			if ( ! Prefs::set( $user, $key, array() === $boards ? null : $boards, $product ) ) {
				return new \WP_Error( 'rooster_admin_save', __( 'That was not saved. Try again.', 'rooster-lms' ), array( 'status' => 500 ) );
			}
			return array(
				'key'     => $key,
				'product' => $product,
				'board'   => $board,
				'value'   => $layout,
			);
		}
		if ( Prefs::TEXT_SIZES === $key ) {
			if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,119}$/', $board ) ) {
				return new \WP_Error( 'rooster_admin_table', __( 'Unknown table.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			$sizes = (array) Prefs::get( $user, Prefs::TEXT_SIZES, $product, array() );
			unset( $sizes[ $board ] );
			if ( null !== $value && 3 !== $value ) {
				$sizes[ $board ] = $value;
			}
			while ( count( $sizes ) > 1 && strlen( (string) wp_json_encode( $sizes ) ) > Prefs::LIMITS[ Prefs::TEXT_SIZES ] ) {
				array_shift( $sizes );
			}
			if ( ! Prefs::set( $user, $key, array() === $sizes ? null : $sizes, $product ) ) {
				return new \WP_Error( 'rooster_admin_save', __( 'That was not saved. Try again.', 'rooster-lms' ), array( 'status' => 500 ) );
			}
			return array(
				'key'     => $key,
				'product' => $product,
				'table'   => $board,
				'value'   => $value,
			);
		}
		if ( Prefs::PANEL_STATE === $key ) {
			if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/', $board ) ) {
				return new \WP_Error( 'rooster_admin_panel', __( 'Unknown panel.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			$panels = (array) Prefs::get( $user, Prefs::PANEL_STATE, $product, array() );
			unset( $panels[ $board ] );
			if ( null !== $value ) {
				$panels[ $board ] = $value;
			}
			while ( count( $panels ) > 1 && strlen( (string) wp_json_encode( $panels ) ) > Prefs::LIMITS[ Prefs::PANEL_STATE ] ) {
				array_shift( $panels );
			}
			if ( ! Prefs::set( $user, $key, array() === $panels ? null : $panels, $product ) ) {
				return new \WP_Error( 'rooster_admin_save', __( 'That was not saved. Try again.', 'rooster-lms' ), array( 'status' => 500 ) );
			}
			return array(
				'key'     => $key,
				'product' => $product,
				'panel'   => $board,
				'value'   => $value,
			);
		}
		if ( Prefs::WINDOWS === $key ) {
			if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/', $board ) ) {
				return new \WP_Error( 'rooster_admin_layout', __( 'Unknown layout.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			$layouts = (array) Prefs::get( $user, Prefs::WINDOWS, $product, array() );
			unset( $layouts[ $board ] );
			if ( null !== $value ) {
				$layouts[ $board ] = $value;
			}
			while ( count( $layouts ) > 1 && strlen( (string) wp_json_encode( $layouts ) ) > Prefs::LIMITS[ Prefs::WINDOWS ] ) {
				array_shift( $layouts );
			}
			if ( ! Prefs::set( $user, $key, array() === $layouts ? null : $layouts, $product ) ) {
				return new \WP_Error( 'rooster_admin_save', __( 'That was not saved. Try again.', 'rooster-lms' ), array( 'status' => 500 ) );
			}
			return array(
				'key'     => $key,
				'product' => $product,
				'layout'  => $board,
				'value'   => $value,
			);
		}
		if ( Prefs::TABLES === $key ) {
			if ( 1 !== preg_match( Guidance::TABLE_PATTERN, $board ) ) {
				return new \WP_Error( 'rooster_admin_table', __( 'Unknown table.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
			$tables = Guidance::store( (array) Prefs::get( $user, Prefs::TABLES, $product, array() ), $board, $value );
			if ( ! Prefs::set( $user, $key, array() === $tables ? null : $tables, $product ) ) {
				return new \WP_Error( 'rooster_admin_save', __( 'That was not saved. Try again.', 'rooster-lms' ), array( 'status' => 500 ) );
			}
			return array(
				'key'     => $key,
				'product' => $product,
				'table'   => $board,
				'value'   => $value,
			);
		}
		if ( ! Prefs::set( $user, $key, $value, $per ? $product : null ) ) {
			return new \WP_Error( 'rooster_admin_save', __( 'That was not saved. Try again.', 'rooster-lms' ), array( 'status' => 500 ) );
		}
		return array(
			'key'     => $key,
			'product' => $per ? $product : '',
			'value'   => $value,
		);
	}

	public static function clean( Registry $registry, string $key, $value, ?array $product ) {
		switch ( $key ) {
			case Prefs::PINS:
				if ( ! is_array( $value ) || count( $value ) > Chrome::MAX_PINS ) {
					return null;
				}
				$visible = $registry->visible( $product['slug'] );
				$out     = array();
				foreach ( $value as $id ) {
					if ( ! is_string( $id ) || ! isset( $visible[ $id ] ) || ! $visible[ $id ]['available'] || ! $visible[ $id ]['pin'] || in_array( $id, $out, true ) ) {
						return null;
					}
					$out[] = $id;
				}
				return $out;
			case Prefs::LAYOUT:
				return HomePage::clean_layout( $value, array_keys( $product['sections'] ) );
			case Prefs::BOARDS:
				return Board::clean( $value );

			case Prefs::AUDIENCES:
				if ( ! is_array( $value ) ) {
					return null;
				}
				$clean = Personas::clean( $product, $value );
				return count( $clean ) === count( $value ) ? $clean : null;
			case Prefs::THEME:
				return is_string( $value ) && in_array( $value, Prefs::THEMES, true ) ? $value : null;
			case Prefs::GUIDANCE:
				return is_string( $value ) && in_array( $value, Prefs::GUIDANCE_LEVELS, true ) ? $value : null;
			case Prefs::TABLES:
				return Guidance::clean_shown( $value );
			case Prefs::PANEL_STATE:
				return Prefs::clean_panel( $value );
			case Prefs::WINDOWS:
				return Prefs::clean_windows( $value );
			case Prefs::TEXT_SIZES:
				return is_numeric( $value ) && isset( Prefs::TEXT_SIZE_LEVELS[ (int) $value ] ) && (float) $value === (float) (int) $value ? (int) $value : null;
			case Prefs::PANELS:
				if ( ! is_array( $value ) || count( $value ) > self::MAX_PANELS ) {
					return null;
				}
				$out = array();
				foreach ( $value as $panel ) {
					if ( ! is_string( $panel ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/', $panel ) || in_array( $panel, $out, true ) ) {
						return null;
					}
					$out[] = $panel;
				}
				return $out;
			case Prefs::HINTS:
				if ( ! is_array( $value ) || count( $value ) > self::MAX_HINTS ) {
					return null;
				}
				$out = array();
				foreach ( $value as $hint ) {
					if ( ! is_string( $hint ) || 1 !== preg_match( '/^[a-z0-9][a-z0-9_\/.-]{0,59}$/', $hint ) || in_array( $hint, $out, true ) ) {
						return null;
					}
					$out[] = $hint;
				}
				return $out;
		}
		return null;
	}
}
