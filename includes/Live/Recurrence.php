<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Recurrence {

	public static function summary( string $rrule, string $tz = 'UTC' ): string {
		try {
			$rule = Rrule::parse( $rrule );
		} catch ( RruleError $e ) {
			unset( $e );
			return $rrule;
		}
		if ( null === $rule ) {
			return __( 'One-off', 'rooster-lms' );
		}
		$days = implode( ', ', array_map( array( self::class, 'weekday' ), $rule->weekdays ) );
		switch ( $rule->freq ) {
			case Rrule::DAILY:
				/* translators: %d: number of days. */
				$text = 1 === $rule->interval ? __( 'Daily', 'rooster-lms' ) : sprintf( _n( 'Every %d day', 'Every %d days', $rule->interval, 'rooster-lms' ), $rule->interval );
				break;
			case Rrule::WEEKLY:
				if ( '' === $days ) {
					/* translators: %d: number of weeks. */
					$text = 1 === $rule->interval ? __( 'Weekly', 'rooster-lms' ) : sprintf( _n( 'Every %d week', 'Every %d weeks', $rule->interval, 'rooster-lms' ), $rule->interval );
				} else {
					$text = 1 === $rule->interval
						/* translators: %s: weekdays, e.g. "Monday, Wednesday". */
						? sprintf( __( 'Weekly on %s', 'rooster-lms' ), $days )
						/* translators: 1: number of weeks, 2: weekdays. */
						: sprintf( _n( 'Every %1$d week on %2$s', 'Every %1$d weeks on %2$s', $rule->interval, 'rooster-lms' ), $rule->interval, $days );
				}
				break;
			default:
				if ( null !== $rule->month_week ) {
					/* translators: 1: an ordinal word (first, second, third, fourth, last), 2: a weekday name. */
					$on = sprintf( __( 'on the %1$s %2$s', 'rooster-lms' ), self::nth( $rule->month_week ), $days );
				} elseif ( null !== $rule->month_day ) {
					/* translators: %d: day of the month. */
					$on = sprintf( __( 'on day %d', 'rooster-lms' ), $rule->month_day );
				} else {
					$on = __( 'on the same day', 'rooster-lms' );
				}
				$text = 1 === $rule->interval
					/* translators: %s: "on day 15", "on the second Tuesday". */
					? sprintf( __( 'Monthly %s', 'rooster-lms' ), $on )
					/* translators: 1: number of months, 2: "on day 15", "on the second Tuesday". */
					: sprintf( _n( 'Every %1$d month %2$s', 'Every %1$d months %2$s', $rule->interval, 'rooster-lms' ), $rule->interval, $on );
				break;
		}
		if ( null !== $rule->count ) {
			/* translators: %s: number of occurrences. */
			$text .= ' · ' . sprintf( _n( '%s time', '%s times', $rule->count, 'rooster-lms' ), number_format_i18n( $rule->count ) );
		} elseif ( null !== $rule->until ) {
			$zone = Schedule::is_zone( $tz ) ? new \DateTimeZone( $tz ) : new \DateTimeZone( 'UTC' );
			/* translators: %s: date. */
			$text .= ' · ' . sprintf( __( 'until %s', 'rooster-lms' ), wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $rule->until->getTimestamp(), $zone ) );
		}
		return $text;
	}

	public static function weekday( string $code ): string {
		$names = array(
			'MO' => __( 'Monday', 'rooster-lms' ),
			'TU' => __( 'Tuesday', 'rooster-lms' ),
			'WE' => __( 'Wednesday', 'rooster-lms' ),
			'TH' => __( 'Thursday', 'rooster-lms' ),
			'FR' => __( 'Friday', 'rooster-lms' ),
			'SA' => __( 'Saturday', 'rooster-lms' ),
			'SU' => __( 'Sunday', 'rooster-lms' ),
		);
		return $names[ $code ] ?? $code;
	}

	public static function nth( int $n ): string {
		return match ( $n ) {
			1 => __( 'first', 'rooster-lms' ),
			2 => __( 'second', 'rooster-lms' ),
			3 => __( 'third', 'rooster-lms' ),
			4 => __( 'fourth', 'rooster-lms' ),
			default => __( 'last', 'rooster-lms' ),
		};
	}
}
