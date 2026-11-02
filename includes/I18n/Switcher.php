<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Switcher {

	private static array $stack = array();

	public static function with( string $lang, callable $callback, bool $locale = true ): mixed {
		$lang = Language::normalize( $lang );
		if ( '' === $lang ) {
			return $callback();
		}
		$provider = Providers::current();
		$previous = self::current();
		$provider->switch_language( $lang );
		$switched      = $locale && switch_to_locale( $provider->locale( $lang ) );
		self::$stack[] = $lang;
		try {
			return $callback();
		} finally {
			array_pop( self::$stack );
			$provider->switch_language( $previous );
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	public static function switched(): bool {
		return array() !== self::$stack;
	}

	public static function current(): string {
		$count = count( self::$stack );
		return $count > 0 ? self::$stack[ $count - 1 ] : Providers::current()->current_language();
	}
}
