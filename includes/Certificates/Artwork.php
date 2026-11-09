<?php

namespace RoosterLMS\Certificates;

defined( 'ABSPATH' ) || exit;

final class Artwork {

	private const ART = array(
		'sky'          => 'light',
		'sky-portrait' => 'light',
		'navy'         => 'dark',
		'midnight'     => 'dark',
	);

	public static function slugs(): array {
		return array_keys( self::ART );
	}

	public static function pick( $value ): string {
		return is_string( $value ) && isset( self::ART[ $value ] ) ? $value : '';
	}

	public static function is_dark( string $slug ): bool {
		return 'dark' === ( self::ART[ $slug ] ?? '' );
	}

	public static function url( string $slug ): string {
		if ( '' === self::pick( $slug ) ) {
			return '';
		}
		return plugins_url( 'assets/certificate/art/' . $slug . '.svg', ROOSTER_LMS_FILE );
	}

	public static function label( string $slug ): string {
		$labels = array(
			'sky'          => __( 'Sky, landscape', 'rooster-lms' ),
			'sky-portrait' => __( 'Sky, portrait', 'rooster-lms' ),
			'navy'         => __( 'Navy', 'rooster-lms' ),
			'midnight'     => __( 'Midnight', 'rooster-lms' ),
		);
		return $labels[ $slug ] ?? $slug;
	}

	public static function card_url( string $starter ): string {
		$starter = sanitize_key( $starter );
		if ( '' === $starter || ! is_file( ROOSTER_LMS_DIR . 'assets/certificate/cards/' . $starter . '.svg' ) ) {
			return '';
		}
		return plugins_url( 'assets/certificate/cards/' . $starter . '.svg', ROOSTER_LMS_FILE );
	}
}
