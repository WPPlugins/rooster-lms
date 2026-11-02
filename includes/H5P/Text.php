<?php

namespace RoosterLMS\H5P;

use RoosterLMS\I18n\Slug;

defined( 'ABSPATH' ) || exit;

final class Text {

	public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	public const SLUG_MAX = 91;

	public const SLUG_FALLBACK = 'interactive-content';

	public static function slug( string $title ): string {
		$slug = Slug::from_name( $title, self::SLUG_MAX, '-' );
		return '' === $slug ? self::SLUG_FALLBACK : $slug;
	}

	public static function json( $value ): string {
		$json = wp_json_encode( $value, self::JSON_FLAGS );
		return is_string( $json ) ? $json : '';
	}

	public static function rejson( string $json ): string {
		$decoded = json_decode( $json );
		return null === $decoded && 'null' !== trim( $json ) ? $json : self::json( $decoded );
	}
}
