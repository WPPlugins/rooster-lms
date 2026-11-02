<?php

namespace RoosterLMS\Account;

use RoosterLMS\Core\Clock;

defined( 'ABSPATH' ) || exit;

final class AnalyticsWindow {

	public const PRESETS = array( 'this_month', 'last_month', 'last_30', 'this_year', 'custom' );

	public const MAX_DAYS = 731;

	public function __construct( public readonly string $preset, public readonly string $from, public readonly string $to ) {}

	public static function make( string $preset, string $from = '', string $to = '' ): self {
		$tz    = wp_timezone();
		$today = ( new \DateTimeImmutable( '@' . Clock::timestamp() ) )->setTimezone( $tz );
		switch ( $preset ) {
			case 'last_month':
				$first = $today->modify( 'first day of last month' );
				return new self( $preset, $first->format( 'Y-m-d' ), $first->modify( 'last day of this month' )->format( 'Y-m-d' ) );
			case 'last_30':
				return new self( $preset, $today->modify( '-29 days' )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) );
			case 'this_year':
				return new self( $preset, $today->format( 'Y' ) . '-01-01', $today->format( 'Y-m-d' ) );
			case 'custom':
				$a = self::day( $from );
				$b = self::day( $to );
				if ( '' !== $a && '' !== $b ) {
					if ( $a > $b ) {
						list( $a, $b ) = array( $b, $a );
					}
					$span = (int) ( new \DateTimeImmutable( $a ) )->diff( new \DateTimeImmutable( $b ) )->days;
					if ( $span >= self::MAX_DAYS ) {
						$a = ( new \DateTimeImmutable( $b ) )->modify( '-' . ( self::MAX_DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
					}
					return new self( 'custom', $a, $b );
				}
				break;
		}
		return new self( 'this_month', $today->format( 'Y-m' ) . '-01', $today->format( 'Y-m-d' ) );
	}

	private static function day( string $day ): string {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return $day;
	}

	public function start_utc(): string {
		return self::utc( $this->from );
	}

	public function end_utc(): string {
		return self::utc( ( new \DateTimeImmutable( $this->to ) )->modify( '+1 day' )->format( 'Y-m-d' ) );
	}

	private static function utc( string $day ): string {
		return ( new \DateTimeImmutable( $day . ' 00:00:00', wp_timezone() ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public function days(): int {
		return (int) ( new \DateTimeImmutable( $this->from ) )->diff( new \DateTimeImmutable( $this->to ) )->days + 1;
	}

	public function by_day(): bool {
		return $this->days() > 400;
	}

	public function sql_length(): int {
		return $this->by_day() ? 10 : 13;
	}

	public function bucket(): string {
		$days = $this->days();
		return $days <= 62 ? 'day' : ( $days <= 190 ? 'week' : 'month' );
	}

	public function bucket_of( string $utc ): string {
		$time  = 13 === strlen( $utc ) ? $utc . ':00:00' : $utc . ' 00:00:00';
		$local = ( new \DateTimeImmutable( $time, new \DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() );
		if ( $this->by_day() ) {
			$local = new \DateTimeImmutable( substr( $utc, 0, 10 ) );
		}
		return self::key( $local, $this->bucket() );
	}

	public function buckets(): array {
		$out    = array();
		$bucket = $this->bucket();
		$day    = new \DateTimeImmutable( $this->from );
		$last   = new \DateTimeImmutable( $this->to );
		while ( $day <= $last ) {
			$key = self::key( $day, $bucket );
			if ( ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
			$day = $day->modify( '+1 day' );
		}
		return $out;
	}

	private static function key( \DateTimeImmutable $day, string $bucket ): string {
		return match ( $bucket ) {
			'week' => $day->modify( '-' . ( (int) $day->format( 'N' ) - 1 ) . ' days' )->format( 'Y-m-d' ),
			'month' => $day->format( 'Y-m' ),
			default => $day->format( 'Y-m-d' ),
		};
	}

	public function label( string $key ): string {
		$utc = new \DateTimeZone( 'UTC' );
		if ( 'month' === $this->bucket() ) {
			$out = wp_date( 'M Y', (int) strtotime( $key . '-01 00:00:00 UTC' ), $utc );
		} else {
			$out = wp_date( 'j M', (int) strtotime( $key . ' 00:00:00 UTC' ), $utc );
		}
		return is_string( $out ) ? $out : $key;
	}

	public function to_array(): array {
		return array(
			'preset'    => $this->preset,
			'from'      => $this->from,
			'to'        => $this->to,
			'start_utc' => $this->start_utc(),
			'end_utc'   => $this->end_utc(),
			'bucket'    => $this->bucket(),
		);
	}
}
