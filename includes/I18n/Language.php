<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Language {

	public static function normalize( string $code ): string {
		$code = str_replace( '_', '-', trim( $code ) );
		if ( 1 !== preg_match( '/^([a-zA-Z]{2,3})(?:-([a-zA-Z]{4}))?(?:-([a-zA-Z]{2}|[0-9]{3}))?$/', $code, $m ) ) {
			return '';
		}
		$tag = strtolower( $m[1] );
		if ( ! empty( $m[2] ) ) {
			$tag .= '-' . ucfirst( strtolower( $m[2] ) );
		}
		if ( ! empty( $m[3] ) ) {
			$tag .= '-' . strtoupper( $m[3] );
		}
		return $tag;
	}

	public static function primary( string $code ): string {
		$parts = explode( '-', self::normalize( $code ) );
		return $parts[0];
	}

	public static function site_language(): string {
		$tag = self::normalize( (string) get_locale() );
		return '' !== $tag ? self::primary( $tag ) : 'en';
	}
}
