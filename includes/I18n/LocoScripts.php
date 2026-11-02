<?php

declare( strict_types=1 );

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class LocoScripts {

	private const DOMAIN = 'rooster-lms';

	public static function register(): void {
		add_filter( 'load_script_translations', array( self::class, 'merge' ), 10, 4 );
	}

	public static function merge( $json, $file, $handle, $domain ) {
		if ( self::DOMAIN !== $domain || ! is_string( $json ) || '' === $json || ! is_string( $file ) || '' === $file
			|| ! defined( 'LOCO_LANG_DIR' ) || ! LOCO_LANG_DIR ) {
			return $json;
		}
		if ( wp_normalize_path( dirname( $file ) ) !== wp_normalize_path( untrailingslashit( ROOSTER_LMS_DIR . 'languages' ) ) ) {
			return $json;
		}
		return self::merged( $json, trailingslashit( (string) LOCO_LANG_DIR ) . 'plugins/' . basename( $file ) );
	}

	public static function merged( string $json, string $custom ): string {
		if ( ! is_readable( $custom ) ) {
			return $json;
		}
		$ours   = json_decode( $json, true );
		$theirs = wp_json_file_decode( $custom, array( 'associative' => true ) );
		if ( empty( $ours['locale_data'] ) || ! is_array( $ours['locale_data'] ) || empty( $theirs['locale_data'] ) || ! is_array( $theirs['locale_data'] ) ) {
			return $json;
		}
		$key  = key( $ours['locale_data'] );
		$base = current( $ours['locale_data'] );
		$mine = current( $theirs['locale_data'] );
		if ( ! is_array( $base ) || ! is_array( $mine ) ) {
			return $json;
		}
		unset( $mine[''] );
		$mine = array_filter(
			$mine,
			static function ( $t ): bool {
				return is_array( $t ) && '' !== implode( '', $t );
			}
		);
		$ours['locale_data'][ $key ] = $mine + $base;
		return (string) wp_json_encode( $ours );
	}
}
