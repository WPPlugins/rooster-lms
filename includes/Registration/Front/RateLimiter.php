<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Core\Clock;

defined( 'ABSPATH' ) || exit;

final class RateLimiter {

	public const OPTION = 'rooster_lms_registration_rate';

	public const GROUP = 'rooster_lms_rate';

	public const WINDOW = HOUR_IN_SECONDS;

	public const MAX_KEYS = 2000;

	public static function limits(): array {
		$defaults = array(
			'ip'    => 10,
			'email' => 3,
		);
		$limits = apply_filters( 'rooster_lms_registration_limits', $defaults );
		return array(
			'ip'    => max( 1, (int) ( is_array( $limits ) ? ( $limits['ip'] ?? 10 ) : 10 ) ),
			'email' => max( 1, (int) ( is_array( $limits ) ? ( $limits['email'] ?? 3 ) : 3 ) ),
		);
	}

	public static function hit( array $buckets ): bool {
		$now     = Clock::timestamp();
		$allowed = true;
		if ( wp_using_ext_object_cache() ) {
			foreach ( $buckets as $subject => $limit ) {
				$key = self::key( (string) $subject, $now );
				wp_cache_add( $key, 0, self::GROUP, self::WINDOW );
				$count = (int) wp_cache_incr( $key, 1, self::GROUP );
				if ( $count > $limit ) {
					$allowed = false;
				}
			}
			return $allowed;
		}
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $stored as $key => $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry[1] ?? 0 ) <= $now ) {
				unset( $stored[ $key ] );
			}
		}
		foreach ( $buckets as $subject => $limit ) {
			$key   = self::key( (string) $subject, 0 );
			$entry = $stored[ $key ] ?? array( 0, $now + self::WINDOW );
			unset( $stored[ $key ] );
			$entry[0]       = (int) $entry[0] + 1;
			$stored[ $key ] = $entry;
			if ( $entry[0] > $limit ) {
				$allowed = false;
			}
		}
		if ( count( $stored ) > self::MAX_KEYS ) {
			$stored = array_slice( $stored, -self::MAX_KEYS, null, true );
		}
		update_option( self::OPTION, $stored, false );
		return $allowed;
	}

	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = apply_filters( 'rooster_lms_registration_client_ip', $ip );
		return is_string( $ip ) ? substr( $ip, 0, 45 ) : '';
	}

	public static function reset(): void {
		delete_option( self::OPTION );
	}

	private static function key( string $subject, int $now ): string {
		$hash = substr( wp_hash( 'rl_rate|' . $subject ), 0, 20 );
		return $now > 0 ? $hash . ':' . (int) floor( $now / self::WINDOW ) : $hash;
	}
}
