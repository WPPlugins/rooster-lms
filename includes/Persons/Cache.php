<?php

namespace RoosterLMS\Persons;

use RoosterLMS\Core\Clock;

defined( 'ABSPATH' ) || exit;

final class Cache {

	public const GROUP = 'rooster_lms_persons';

	public const TTL = HOUR_IN_SECONDS;

	public static function version(): int {
		$version = wp_cache_get( 'version', self::GROUP );
		if ( ! is_numeric( $version ) || (int) $version <= 0 ) {
			$version = 1;
			wp_cache_set( 'version', $version, self::GROUP );
		}
		return (int) $version;
	}

	public static function bump(): void {
		wp_cache_set( 'version', self::version() + 1, self::GROUP );
		LinkedTargets::changed();
	}

	public static function key( string $surface, array $attributes, string $lang ): string {
		ksort( $attributes );
		return sanitize_key( $surface ) . ':' . self::version() . ':' . $lang . ':' . ApparentRoot::key() . ':' . Clock::site_today() . ':' . md5( (string) wp_json_encode( $attributes ) );
	}

	public static function get( string $key ) {
		$found = false;
		$value = wp_cache_get( $key, self::GROUP, false, $found );
		return $found ? $value : null;
	}

	public static function set( string $key, $value ): void {
		wp_cache_set( $key, $value, self::GROUP, self::TTL );
	}
}
