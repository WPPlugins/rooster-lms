<?php

namespace RoosterLMS\Certificates;

defined( 'ABSPATH' ) || exit;

final class Starters {

	public const SLUGS = array( 'landscape-classic', 'landscape-modern', 'portrait-classic', 'portrait-minimal' );

	public const DIR = 'templates/certificate/starters/';

	public static function all(): array {
		$out = array();
		foreach ( self::SLUGS as $slug ) {
			$starter = self::get( $slug );
			if ( null !== $starter ) {
				$out[] = $starter;
			}
		}
		return $out;
	}

	public static function get( string $slug ): ?array {
		if ( ! in_array( $slug, self::SLUGS, true ) ) {
			return null;
		}
		$base = ROOSTER_LMS_DIR . self::DIR . $slug;
		if ( ! is_readable( $base . '.html' ) || ! is_readable( $base . '.json' ) ) {
			return null;
		}
		$body = (string) file_get_contents( $base . '.html' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a bundled starter file.
		$raw  = wp_json_file_decode( $base . '.json', array( 'associative' => true ) );
		if ( '' === trim( $body ) || ! is_array( $raw ) ) {
			return null;
		}
		$design = CertificateDesign::from( $raw );
		return array(
			'slug'        => $slug,
			'title'       => self::titles()[ $slug ],
			'orientation' => $design->orientation,
			'body'        => strtr( $body, self::phrases() ),
			'design'      => $design->to_array(),
		);
	}

	public static function titles(): array {
		return array(
			'landscape-classic' => __( 'Landscape, classic', 'rooster-lms' ),
			'landscape-modern'  => __( 'Landscape, modern', 'rooster-lms' ),
			'portrait-classic'  => __( 'Portrait, classic', 'rooster-lms' ),
			'portrait-minimal'  => __( 'Portrait, minimal', 'rooster-lms' ),
		);
	}

	private static function phrases(): array {
		return array(
			'[[presented_to]]' => esc_html__( 'Presented to', 'rooster-lms' ),
			'[[code]]'         => esc_html__( 'Certificate code', 'rooster-lms' ),
		);
	}
}
