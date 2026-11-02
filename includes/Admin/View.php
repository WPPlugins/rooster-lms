<?php

namespace RoosterLMS\Admin;

defined( 'ABSPATH' ) || exit;

final class View {

	public const ARG = 'rooster_view';

	public const ACTION = 'rooster_admin_view';

	public static function nonce(): string {
		$key = get_current_user_id() . '|' . wp_get_session_token() . '|' . wp_nonce_tick( self::ACTION );
		if ( ! isset( self::$nonces[ $key ] ) ) {
			self::$nonces = array( $key => wp_create_nonce( self::ACTION ) );
		}
		return self::$nonces[ $key ];
	}

	private static array $nonces = array();

	public static function url( string $url ): string {
		$hash     = strpos( $url, '#' );
		$fragment = false === $hash ? '' : substr( $url, $hash );
		$url      = false === $hash ? $url : substr( $url, 0, $hash );
		$url      = rtrim( (string) preg_replace( '/([?&])' . self::ARG . '=[^&]*(?:&|$)/', '$1', $url ), '?&' );
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . self::ARG . '=' . rawurlencode( self::nonce() ) . $fragment;
	}

	public static function admin( string $path ): string {
		return self::url( admin_url( $path ) );
	}

	public static function sign( string $url ): string {
		if ( '' === $url ) {
			return $url;
		}
		$args = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$page = (string) ( $args['page'] ?? '' );
		unset( $args[ self::ARG ], $args['page'], $args['post_type'], $args['taxonomy'] );
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$admin = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
		$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
		$ours  = '' === $host || (string) wp_parse_url( admin_url(), PHP_URL_HOST ) === $host;
		$in    = '' === $path || ! str_contains( $path, '/' ) || str_starts_with( $path, $admin );
		if ( ! $ours || ! $in || '' === $page || array() === $args ) {
			return $url;
		}
		return self::url( $url );
	}

	public static function link( string $url ): string {
		return did_action( 'template_redirect' ) > 0 || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ? self::sign( $url ) : $url;
	}

	public static function field(): string {
		return '<input type="hidden" name="' . esc_attr( self::ARG ) . '" value="' . esc_attr( self::nonce() ) . '" />';
	}
}
