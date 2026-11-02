<?php

namespace RoosterLMS\Import\Lms;

defined( 'ABSPATH' ) || exit;

final class TimeRules {

	private const FORMAT = 'Y-m-d H:i:s';

	public static function from_unix( $value ): ?string {
		$t = is_scalar( $value ) && is_numeric( (string) $value ) ? (int) $value : 0;
		return $t > 0 ? gmdate( self::FORMAT, $t ) : null;
	}

	public static function from_utc( $value ): ?string {
		$naive = self::naive( $value );
		return null === $naive ? null : gmdate( self::FORMAT, $naive );
	}

	public static function from_local_unix( $value, ?\DateTimeZone $zone = null ): ?string {
		$t = is_scalar( $value ) && is_numeric( (string) $value ) ? (int) $value : 0;
		return $t > 0 ? gmdate( self::FORMAT, self::resolve( $t, $zone ?? wp_timezone() )[0] ) : null;
	}

	public static function from_local( $value, ?\DateTimeZone $zone = null ): ?string {
		$naive = self::naive( $value );
		return null === $naive ? null : gmdate( self::FORMAT, self::resolve( $naive, $zone ?? wp_timezone() )[0] );
	}

	public static function from_zone( $value, string $zone ): ?string {
		$tz = self::zone( $zone );
		return null === $tz ? null : self::from_local( $value, $tz );
	}

	public static function ambiguous( $value, ?\DateTimeZone $zone = null ): bool {
		$naive = is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : self::naive( $value );
		return null !== $naive && $naive > 0 && self::resolve( $naive, $zone ?? wp_timezone() )[1];
	}

	public static function zone( string $name ): ?\DateTimeZone {
		$name = trim( $name );
		if ( '' === $name || ! in_array( $name, \DateTimeZone::listIdentifiers(), true ) ) {
			return 'UTC' === $name ? new \DateTimeZone( 'UTC' ) : null;
		}
		return new \DateTimeZone( $name );
	}

	public static function site_zone_name(): string {
		return wp_timezone()->getName();
	}

	public static function resolve( int $naive, \DateTimeZone $zone ): array {
		$at      = static fn( int $t ): int => $zone->getOffset( new \DateTimeImmutable( '@' . $t ) );
		$offsets = array_values( array_unique( array( $at( $naive - 86400 ), $at( $naive ), $at( $naive + 86400 ) ) ) );
		$valid   = array();
		foreach ( $offsets as $offset ) {
			$t = $naive - $offset;
			if ( $at( $t ) === $offset ) {
				$valid[] = $t;
			}
		}
		if ( array() === $valid ) {
			return array( $naive - $offsets[0], false );
		}
		$valid = array_values( array_unique( $valid ) );
		sort( $valid );
		return array( $valid[0], count( $valid ) > 1 );
	}

	private static function naive( $value ): ?int {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( str_replace( 'T', ' ', $value ) );
		if ( '' === $value || str_starts_with( $value, '0000-00-00' ) ) {
			return null;
		}
		$utc = new \DateTimeZone( 'UTC' );
		foreach ( array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d' ) as $format ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, $utc );
			if ( false !== $date && $date->format( $format ) === $value ) {
				return $date->getTimestamp();
			}
		}
		return null;
	}
}
