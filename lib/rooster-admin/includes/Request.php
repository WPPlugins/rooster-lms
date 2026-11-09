<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Request {

	public const VIEW_ARG = 'rooster_view';

	public const VIEW_ACTION = 'rooster_admin_view';

	public static function key( string $name ): string {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return '';
		}
		return isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ? sanitize_key( wp_unslash( (string) $_GET[ $name ] ) ) : '';
	}

	public static function text( string $name ): ?string {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return null;
		}
		return isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) ) : null;
	}

	public static function number( string $name ): int {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return 0;
		}
		return isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ? absint( wp_unslash( $_GET[ $name ] ) ) : 0;
	}

	public static function values( array $names ): array {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return array();
		}
		$out = array();
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( isset( $_GET[ $name ] ) ) {
				$out[ $name ] = map_deep( wp_unslash( $_GET[ $name ] ), 'sanitize_text_field' );
			}
		}
		return $out;
	}

	public static function view_data( Registry $registry ): array {
		return array(
			'nonce' => wp_create_nonce( self::VIEW_ACTION ),
			'pages' => self::pages( $registry ),
			'admin' => (string) wp_parse_url( admin_url(), PHP_URL_PATH ),
			'ok'    => self::view_ok(),
		);
	}

	public static function pages( Registry $registry ): array {
		$pages = array();
		foreach ( $registry->products() as $product ) {
			$pages[] = (string) ( $product['home']['slug'] ?? '' );
		}
		foreach ( $registry->visible( null ) as $entry ) {
			$pages[] = (string) ( $entry['args']['page'] ?? '' );
		}
		return array_values( array_unique( array_filter( $pages ) ) );
	}

	public static function view_ok(): bool {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return false;
		}
		return true;
	}

	public static function view_url( string $url ): string {
		if ( '' === $url || ! is_admin() ) {
			return $url;
		}
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$args  = array();
		wp_parse_str( $query, $args );
		$page = (string) ( $args['page'] ?? '' );
		unset( $args[ self::VIEW_ARG ], $args['page'], $args['post_type'], $args['taxonomy'] );
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$admin = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
		$here  = '' === $path || ! str_contains( $path, '/' ) || str_starts_with( $path, $admin );
		if ( '' === $page || array() === $args || ! $here ) {
			return $url;
		}
		return rooster_admin_view_url( $url );
	}

	public static function view_field(): string {
		return is_admin() ? rooster_admin_view_field() : '';
	}

	public static function uri(): string {
		return isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	}

	public static function address(): array {
		$args = array();
		wp_parse_str( (string) wp_parse_url( self::uri(), PHP_URL_QUERY ), $args );
		$out = array();
		foreach ( $args as $name => $value ) {
			$name = (string) $name;
			if ( self::VIEW_ARG !== $name && is_scalar( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $name ) ) {
				$out[ $name ] = sanitize_text_field( (string) $value );
			}
		}
		return $out;
	}
}
