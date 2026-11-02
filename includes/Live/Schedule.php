<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Schedule {

	public const MAX_OCCURRENCES = 500;

	public const HORIZON_MONTHS = 18;

	private const MAX_STEPS = 100000;

	public const LOCAL_FORMAT = 'Y-m-d H:i:s';

	private static ?array $zones = null;

	public static function occurrences( string $local_start, string $tz, int $duration_min, string $rrule, \DateTimeImmutable $from_utc, \DateTimeImmutable $to_utc, int $max ): array {
		$max  = min( $max, self::MAX_OCCURRENCES );
		$rule = Rrule::parse( $rrule );
		$zone = self::zone( $tz );
		self::parse_local( $local_start );
		if ( $max <= 0 || $to_utc <= $from_utc ) {
			return array();
		}
		$duration = max( 0, $duration_min ) * 60;
		$from     = $from_utc->getTimestamp();
		$to       = $to_utc->getTimestamp();
		$floor = gmdate( 'Y-m-d', $from - $duration - 2 * 86400 );
		$out   = array();
		foreach ( self::walk( $local_start, $rule ) as $date => $time ) {
			if ( $date < $floor ) {
				continue;
			}
			$start = self::instant( $date . ' ' . $time, $zone );
			if ( null !== $rule && null !== $rule->until && $start > $rule->until->getTimestamp() ) {
				break;
			}
			if ( $start >= $to ) {
				break;
			}
			if ( $start + $duration > $from ) {
				$out[] = array(
					'start' => self::utc( $start ),
					'end'   => self::utc( $start + $duration ),
				);
				if ( count( $out ) >= $max ) {
					break;
				}
			}
		}
		return $out;
	}

	public static function series_end( string $local_start, string $tz, int $duration_min, string $rrule ): ?\DateTimeImmutable {
		$rule = Rrule::parse( $rrule );
		$zone = self::zone( $tz );
		self::parse_local( $local_start );
		if ( null !== $rule && ! $rule->is_finite() ) {
			return null;
		}
		$last = null;
		foreach ( self::walk( $local_start, $rule ) as $date => $time ) {
			$start = self::instant( $date . ' ' . $time, $zone );
			if ( null !== $rule && null !== $rule->until && $start > $rule->until->getTimestamp() ) {
				break;
			}
			$last = $start;
		}
		return null === $last ? null : self::utc( $last + max( 0, $duration_min ) * 60 );
	}

	public static function utc_of_local( string $local, string $tz ): \DateTimeImmutable {
		return self::utc( self::instant( self::parse_local( $local ), self::zone( $tz ) ) );
	}

	public static function local_of_utc( \DateTimeImmutable $utc, string $tz ): string {
		return $utc->setTimezone( self::zone( $tz ) )->format( self::LOCAL_FORMAT );
	}

	public static function state( \DateTimeImmutable $start_utc, \DateTimeImmutable $end_utc, int $join_before_min, \DateTimeImmutable $now_utc ): LiveState {
		$now   = $now_utc->getTimestamp();
		$start = $start_utc->getTimestamp();
		if ( $now >= $end_utc->getTimestamp() ) {
			return LiveState::ENDED;
		}
		if ( $now >= $start ) {
			return LiveState::RUNNING;
		}
		if ( $now >= $start - max( 0, $join_before_min ) * 60 ) {
			return LiveState::OPEN;
		}
		return LiveState::UPCOMING;
	}

	public static function is_zone( string $tz ): bool {
		if ( null === self::$zones ) {
			self::$zones = array_flip( \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ) );
		}
		return isset( self::$zones[ $tz ] );
	}

	public static function is_local( string $local ): bool {
		try {
			self::parse_local( $local );
			return true;
		} catch ( \InvalidArgumentException $e ) {
			return false;
		}
	}

	private static function zone( string $tz ): \DateTimeZone {
		if ( ! self::is_zone( $tz ) ) {
			self::fail( 'Not an IANA time zone: ' . $tz );
		}
		return new \DateTimeZone( $tz );
	}

	private static function parse_local( string $local ): string {
		$local = trim( $local );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $local ) ) {
			$local .= ':00';
		}
		$utc    = new \DateTimeZone( 'UTC' );
		$parsed = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $local ) ? \DateTimeImmutable::createFromFormat( '!' . self::LOCAL_FORMAT, $local, $utc ) : false;
		if ( false === $parsed || $parsed->format( self::LOCAL_FORMAT ) !== $local ) {
			self::fail( 'Not a local time Y-m-d H:i:s: ' . $local );
		}
		return $local;
	}

	private static function walk( string $local_start, ?Rrule $rule ): \Generator {
		$local = self::parse_local( $local_start );
		$date  = substr( $local, 0, 10 );
		$time  = substr( $local, 11 );
		if ( null === $rule ) {
			yield $date => $time;
			return;
		}
		$utc   = new \DateTimeZone( 'UTC' );
		$first = new \DateTimeImmutable( $date, $utc );
		$count = 0;
		for ( $k = 0; $k < self::MAX_STEPS; $k++ ) {
			foreach ( self::period_dates( $first, $rule, $k ) as $candidate ) {
				if ( $candidate < $date ) {
					continue;
				}
				yield $candidate => $time;
				++$count;
				if ( null !== $rule->count && $count >= $rule->count ) {
					return;
				}
			}
		}
	}

	private static function period_dates( \DateTimeImmutable $first, Rrule $rule, int $k ): array {
		if ( Rrule::DAILY === $rule->freq ) {
			return array( $first->modify( '+' . ( $k * $rule->interval ) . ' days' )->format( 'Y-m-d' ) );
		}
		if ( Rrule::WEEKLY === $rule->freq ) {
			$monday = $first->modify( '-' . ( (int) $first->format( 'N' ) - 1 ) . ' days' )->modify( '+' . ( $k * $rule->interval * 7 ) . ' days' );
			$days   = array() === $rule->weekdays ? array( Rrule::WEEKDAYS[ (int) $first->format( 'N' ) - 1 ] ) : $rule->weekdays;
			$out    = array();
			foreach ( $days as $day ) {
				$out[] = $monday->modify( '+' . (int) array_search( $day, Rrule::WEEKDAYS, true ) . ' days' )->format( 'Y-m-d' );
			}
			return $out;
		}
		$month = $first->modify( 'first day of this month' )->modify( '+' . ( $k * $rule->interval ) . ' months' );
		$days  = (int) $month->format( 't' );
		if ( null !== $rule->month_week ) {
			$weekday = (int) array_search( $rule->weekdays[0], Rrule::WEEKDAYS, true ) + 1;
			if ( $rule->month_week > 0 ) {
				$day = 1 + ( $weekday - (int) $month->format( 'N' ) + 7 ) % 7 + 7 * ( $rule->month_week - 1 );
			} else {
				$last = $month->modify( '+' . ( $days - 1 ) . ' days' );
				$day  = $days - ( (int) $last->format( 'N' ) - $weekday + 7 ) % 7;
			}
		} else {
			$day = $rule->month_day ?? (int) $first->format( 'j' );
		}
		if ( $day < 1 || $day > $days ) {
			return array();
		}
		return array( $month->format( 'Y-m-' ) . str_pad( (string) $day, 2, '0', STR_PAD_LEFT ) );
	}

	private static function instant( string $local, \DateTimeZone $zone ): int {
		$wall   = ( new \DateTimeImmutable( $local, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$before = $zone->getOffset( new \DateTimeImmutable( '@' . ( $wall - 86400 ) ) );
		$after  = $zone->getOffset( new \DateTimeImmutable( '@' . ( $wall + 86400 ) ) );
		$valid  = array();
		foreach ( array_unique( array( $before, $after ) ) as $offset ) {
			$candidate = $wall - $offset;
			if ( $zone->getOffset( new \DateTimeImmutable( '@' . $candidate ) ) === $offset ) {
				$valid[] = $candidate;
			}
		}
		return array() === $valid ? $wall - $before : min( $valid );
	}

	private static function utc( int $timestamp ): \DateTimeImmutable {
		return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
	}

	private static function fail( string $message ): never {
		$exception = new \InvalidArgumentException( $message );
		throw $exception;
	}
}
