<?php

namespace RoosterLMS\Live;

use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class LiveSettings {

	public static function join_before(): int {
		return max( 0, min( 1440, (int) Settings::get( 'live_join_before' ) ) );
	}

	public static function hide_ended_links(): bool {
		return (bool) Settings::get( 'live_hide_ended_links' );
	}

	public static function stored_zone(): string {
		$zone = (string) Settings::get( 'live_timezone' );
		return Schedule::is_zone( $zone ) ? $zone : '';
	}

	public static function default_zone(): string {
		$zone = self::stored_zone();
		return '' !== $zone ? $zone : self::site_zone();
	}

	public static function site_zone(): string {
		$site = (string) get_option( 'timezone_string', '' );
		if ( '' !== $site && Schedule::is_zone( $site ) ) {
			return $site;
		}
		$tz = wp_timezone_string();
		if ( Schedule::is_zone( $tz ) ) {
			return $tz;
		}
		return self::offset_zone( $tz ) ?? 'UTC';
	}

	public static function offset_zone( string $offset ): ?string {
		if ( ! preg_match( '/^(?:UTC|GMT)?\s*([+-])(\d{1,2})(?::?(\d{2}))?$/i', trim( $offset ), $m ) ) {
			return null;
		}
		$hours   = (int) $m[2];
		$minutes = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : 0;
		if ( 0 !== $minutes || $hours > 14 ) {
			return null;
		}
		if ( 0 === $hours ) {
			return 'UTC';
		}
		$zone = 'Etc/GMT' . ( '+' === $m[1] ? '-' : '+' ) . $hours;
		return Schedule::is_zone( $zone ) ? $zone : null;
	}

	public static function site_zone_note(): string {
		$site = (string) get_option( 'timezone_string', '' );
		if ( '' !== $site && Schedule::is_zone( $site ) ) {
			return '';
		}
		$tz = wp_timezone_string();
		if ( Schedule::is_zone( $tz ) ) {
			return '';
		}
		return null === self::offset_zone( $tz ) ? 'site_zone_offset_unmapped' : 'site_zone_offset';
	}

	public static function offset_warning(): string {
		$note = '' === self::stored_zone() ? self::site_zone_note() : '';
		if ( '' === $note ) {
			return '';
		}
		$offset = wp_timezone_string();
		if ( 'site_zone_offset' === $note ) {
			return sprintf(
				/* translators: 1: UTC offset such as +03:00, 2: time zone name such as Etc/GMT-3. */
				__( 'The site\'s time zone is a UTC offset (%1$s), which has no daylight saving time: new sessions use %2$s. Choose a city in Settings → General, or a default time zone here, so that lessons follow the clock changes.', 'rooster-lms' ),
				$offset,
				self::site_zone()
			);
		}
		return sprintf(
			/* translators: %s: UTC offset such as +05:30. */
			__( 'The site\'s time zone is a UTC offset (%s) that no time zone name matches: new sessions use UTC. Choose a city in Settings → General, or a default time zone here.', 'rooster-lms' ),
			$offset
		);
	}
}
