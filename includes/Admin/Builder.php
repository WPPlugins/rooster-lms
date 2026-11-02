<?php

namespace RoosterLMS\Admin;

use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class Builder {

	public const HANDLE = 'rooster-lms-org-builder';

	public const DEPS = array( 'react', 'react-dom', 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-a11y', 'wp-hooks', 'wp-dom-ready', 'wp-url' );

	public const BOOT_GLOBAL = 'roosterLmsBuilder';

	public const MOUNT_CLASS = 'rl-org-builder';

	public static function register_script(): string {
		if ( wp_script_is( self::HANDLE, 'registered' ) ) {
			return self::HANDLE;
		}
		$dir  = CategoryTreePage::build_dir();
		$root = untrailingslashit( wp_normalize_path( ROOSTER_LMS_DIR ) );
		if ( '' === $dir || ! str_starts_with( $dir . '/', $root . '/' ) || ! is_readable( $dir . '/org-builder.js' ) || ! is_readable( $dir . '/org-builder.asset.php' ) ) {
			return '';
		}
		$meta    = include $dir . '/org-builder.asset.php';
		$meta    = is_array( $meta ) ? $meta : array();
		$version = is_string( $meta['version'] ?? null ) ? $meta['version'] : ROOSTER_LMS_VERSION;
		$deps    = array_values( array_unique( array_merge( self::DEPS, array_filter( (array) ( $meta['dependencies'] ?? array() ), 'is_string' ) ) ) );
		$url     = plugins_url( ltrim( substr( $dir, strlen( $root ) ), '/' ) . '/', ROOSTER_LMS_FILE );
		wp_register_script( self::HANDLE, $url . 'org-builder.js', $deps, $version, array( 'in_footer' => true ) );
		wp_set_script_translations( self::HANDLE, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		foreach ( glob( $dir . '/org-builder-*.js' ) ?: array() as $chunk ) { // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- glob() answers false on error.
			$name   = basename( $chunk, '.js' );
			$handle = 'rooster-lms-' . $name;
			wp_register_script( $handle, $url . $name . '.js', array( self::HANDLE ), $version, array( 'in_footer' => true ) );
			$json         = load_script_textdomain( $handle, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
			$translations = is_string( $json ) && '' !== $json ? json_decode( $json ) : null;
			if ( is_object( $translations ) ) {
				wp_add_inline_script(
					self::HANDLE,
					'( function( domain, translations ) { var data = translations.locale_data[ domain ] || translations.locale_data.messages; data[""].domain = domain; wp.i18n.setLocaleData( data, domain ); } )( "rooster-lms", ' . wp_json_encode( $translations, JSON_HEX_TAG | JSON_HEX_AMP ) . ' );',
					'before'
				);
			}
		}
		$css = is_readable( $dir . '/org-builder.css' ) ? 'org-builder.css' : ( is_readable( $dir . '/style-org-builder.css' ) ? 'style-org-builder.css' : '' );
		if ( '' !== $css ) {
			wp_register_style( self::HANDLE, $url . $css, array( Assets::UI, Assets::DOCK ), $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
		return self::HANDLE;
	}

	public static function mount_html( string $mode, array $data = array(), string $fallback = '' ): string {
		$attrs = ' data-mode="' . esc_attr( 'template' === $mode ? 'template' : 'org' ) . '"';
		foreach ( $data as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( 1 === preg_match( '/^[a-z][a-z0-9-]*$/', $name ) && 'mode' !== $name ) {
				$attrs .= ' data-' . $name . '="' . esc_attr( (string) $value ) . '"';
			}
		}
		$inner = '' !== $fallback ? $fallback : '<p class="rl-org-builder__loading">' . esc_html__( 'Loading the structure…', 'rooster-lms' ) . '</p>';
		return '<div class="' . esc_attr( self::MOUNT_CLASS ) . '"' . $attrs . '>' . $inner . '</div>';
	}

	public static function boot( array $boot ): bool {
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			return false;
		}
		return wp_add_inline_script( self::HANDLE, 'window.' . self::BOOT_GLOBAL . ' = ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
	}
}
