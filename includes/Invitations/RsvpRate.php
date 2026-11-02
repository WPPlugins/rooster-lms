<?php

namespace RoosterLMS\Invitations;

use RoosterLMS\Core\Clock;
use RoosterLMS\Registration\Front\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class RsvpRate {

	public const OPTION = 'rooster_lms_rsvp_rate';

	public const GROUP = 'rooster_lms_rsvp_rate';

	public const LIMIT = 30;

	public const WINDOW = HOUR_IN_SECONDS;

	public const MAX_KEYS = 200;

	public static function blocked(): bool {
		$key = self::key();
		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, self::GROUP ) >= self::limit();
		}
		$all = wp_load_alloptions();
		if ( ! isset( $all[ self::OPTION ] ) ) {
			return false;
		}
		$stored = maybe_unserialize( $all[ self::OPTION ] );
		$entry  = is_array( $stored ) ? ( $stored[ $key ] ?? null ) : null;
		return is_array( $entry ) && (int) ( $entry[1] ?? 0 ) > Clock::timestamp() && (int) ( $entry[0] ?? 0 ) >= self::limit();
	}

	public static function fail(): void {
		$key = self::key();
		$now = Clock::timestamp();
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::GROUP, self::WINDOW );
			wp_cache_incr( $key, 1, self::GROUP );
			return;
		}
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $stored as $k => $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry[1] ?? 0 ) <= $now ) {
				unset( $stored[ $k ] );
			}
		}
		$entry          = $stored[ $key ] ?? array( 0, $now + self::WINDOW );
		$entry[0]       = (int) $entry[0] + 1;
		$stored[ $key ] = $entry;
		if ( count( $stored ) > self::MAX_KEYS ) {
			$stored = array_slice( $stored, -self::MAX_KEYS, null, true );
		}
		update_option( self::OPTION, $stored, true );
	}

	public static function reset(): void {
		delete_option( self::OPTION );
	}

	public static function limit(): int {
		return max( 1, (int) apply_filters( 'rooster_lms_rsvp_rate_limit', self::LIMIT ) );
	}

	private static function key(): string {
		return substr( wp_hash( 'rl_rsvp|' . RateLimiter::client_ip() ), 0, 20 );
	}
}
