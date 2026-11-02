<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Live\LiveSettings;

defined( 'ABSPATH' ) || exit;

final class CalendarRange {

	public const MAX_DAYS = 62;

	public const MAX_DURATION_MIN = 1440;

	public const PATTERN = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/';

	public function __construct(
		public readonly \DateTimeImmutable $start,
		public readonly \DateTimeImmutable $end
	) {}

	public static function is_valid_input( $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::PATTERN, trim( $value ) );
	}

	public static function parse( string $start, string $end, ?\DateTimeZone $zone = null ): ?self {
		$from = self::instant( $start, $zone );
		$to   = self::instant( $end, $zone );
		if ( null === $from || null === $to || $to <= $from ) {
			return null;
		}
		if ( $to->getTimestamp() - $from->getTimestamp() > self::MAX_DAYS * DAY_IN_SECONDS + HOUR_IN_SECONDS ) {
			return null;
		}
		return new self( $from, $to );
	}

	private static function instant( string $value, ?\DateTimeZone $zone ): ?\DateTimeImmutable {
		$value = trim( $value );
		if ( ! self::is_valid_input( $value ) ) {
			return null;
		}
		try {
			$zone ??= new \DateTimeZone( LiveSettings::site_zone() );
			$t      = new \DateTimeImmutable( str_replace( ' ', 'T', $value ), $zone );
		} catch ( \Exception $e ) {
			unset( $e );
			return null;
		}
		return $t;
	}

	public function days(): float {
		return ( $this->end->getTimestamp() - $this->start->getTimestamp() ) / DAY_IN_SECONDS;
	}

	public function utc_start(): string {
		return gmdate( 'Y-m-d H:i:s', $this->start->getTimestamp() );
	}

	public function utc_end(): string {
		return gmdate( 'Y-m-d H:i:s', $this->end->getTimestamp() );
	}

	public function utc_lower_bound(): string {
		return gmdate( 'Y-m-d H:i:s', $this->start->getTimestamp() - self::MAX_DURATION_MIN * MINUTE_IN_SECONDS );
	}

	public function iso_start(): string {
		return $this->start->format( 'Y-m-d\TH:i:sP' );
	}

	public function iso_end(): string {
		return $this->end->format( 'Y-m-d\TH:i:sP' );
	}

	public static function month_grid( string $month, \DateTimeZone $zone, int $start_of_week ): ?self {
		$first = \DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01', $zone );
		if ( false === $first ) {
			return null;
		}
		$lead  = ( (int) $first->format( 'w' ) - ( $start_of_week % 7 ) + 7 ) % 7;
		$start = $first->modify( '-' . $lead . ' days' );
		return new self( $start, $start->modify( '+42 days' ) );
	}

	public static function week_of( string $day, \DateTimeZone $zone, int $start_of_week ): ?self {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, $zone );
		if ( false === $date ) {
			return null;
		}
		$lead  = ( (int) $date->format( 'w' ) - ( $start_of_week % 7 ) + 7 ) % 7;
		$start = $date->modify( '-' . $lead . ' days' );
		return new self( $start, $start->modify( '+7 days' ) );
	}
}
