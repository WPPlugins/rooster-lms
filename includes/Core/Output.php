<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- writes a response body to php://output, not the WordPress filesystem.

namespace RoosterLMS\Core;

defined( 'ABSPATH' ) || exit;

final class Output {

	public static function body( string $body, $out = null ): void {
		$stream = is_resource( $out ) ? $out : fopen( 'php://output', 'wb' );
		if ( false === $stream ) {
			return;
		}
		fwrite( $stream, $body );
		if ( $stream !== $out ) {
			fclose( $stream );
		}
	}

	public static function style( string $handle, string $css ): void {
		$styles = wp_styles();
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, false, array(), ROOSTER_LMS_VERSION );
		}
		$styles->add_data( $handle, 'after', array( $css ) );
		$styles->done = array_values( array_diff( $styles->done, array( $handle ) ) );
		wp_print_styles( array( $handle ) );
	}
}
