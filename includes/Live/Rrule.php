<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Rrule {

	public const DAILY = 'DAILY';

	public const WEEKLY = 'WEEKLY';

	public const MONTHLY = 'MONTHLY';

	public const WEEKDAYS = array( 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' );

	public const MAX_INTERVAL = array(
		self::DAILY   => 90,
		self::WEEKLY  => 12,
		self::MONTHLY => 3,
	);

	public const MAX_COUNT = 500;

	public const UNTIL_FORMAT = 'Ymd\THis\Z';

	private function __construct(
		public readonly string $freq,
		public readonly int $interval,
		public readonly array $weekdays,
		public readonly ?int $month_day,
		public readonly ?int $month_week,
		public readonly ?int $count,
		public readonly ?\DateTimeImmutable $until
	) {}

	public static function create( string $freq, int $interval = 1, array $weekdays = array(), ?int $month_day = null, ?int $month_week = null, ?int $count = null, ?\DateTimeImmutable $until = null ): self {
		$freq = strtoupper( trim( $freq ) );
		if ( ! isset( self::MAX_INTERVAL[ $freq ] ) ) {
			RruleError::raise( RruleError::FREQ, 'FREQ must be DAILY, WEEKLY or MONTHLY.' );
		}
		if ( $interval < 1 || $interval > self::MAX_INTERVAL[ $freq ] ) {
			RruleError::raise( RruleError::INTERVAL, 'INTERVAL must be between 1 and ' . self::MAX_INTERVAL[ $freq ] . ' for ' . $freq . '.' );
		}
		$days = array();
		foreach ( $weekdays as $day ) {
			$day = strtoupper( trim( (string) $day ) );
			if ( ! in_array( $day, self::WEEKDAYS, true ) ) {
				RruleError::raise( RruleError::BYDAY, 'BYDAY takes the weekday codes MO, TU, WE, TH, FR, SA, SU.' );
			}
			if ( in_array( $day, $days, true ) ) {
				RruleError::raise( RruleError::BYDAY, 'BYDAY names a weekday twice.' );
			}
			$days[] = $day;
		}
		usort( $days, static fn( string $a, string $b ): int => array_search( $a, self::WEEKDAYS, true ) <=> array_search( $b, self::WEEKDAYS, true ) );
		if ( self::DAILY === $freq && array() !== $days ) {
			RruleError::raise( RruleError::BYDAY, 'A DAILY rule takes no BYDAY.' );
		}
		if ( self::MONTHLY !== $freq && ( null !== $month_day || null !== $month_week ) ) {
			RruleError::raise( RruleError::BYMONTHDAY, 'BYMONTHDAY and the nth weekday are for MONTHLY rules only.' );
		}
		if ( self::MONTHLY === $freq ) {
			if ( null !== $month_day && ( null !== $month_week || array() !== $days ) ) {
				RruleError::raise( RruleError::BYMONTHDAY, 'A MONTHLY rule takes BYMONTHDAY or BYDAY, not both.' );
			}
			if ( null !== $month_day && ( $month_day < 1 || $month_day > 31 ) ) {
				RruleError::raise( RruleError::BYMONTHDAY, 'BYMONTHDAY must be between 1 and 31.' );
			}
			if ( ( null === $month_week ) !== ( array() === $days ) ) {
				RruleError::raise( RruleError::BYDAY, 'A MONTHLY BYDAY is one weekday with its week, e.g. 2TU or -1FR.' );
			}
			if ( null !== $month_week && ( count( $days ) !== 1 || ! in_array( $month_week, array( -1, 1, 2, 3, 4 ), true ) ) ) {
				RruleError::raise( RruleError::BYDAY, 'A MONTHLY BYDAY is one weekday in week 1, 2, 3, 4 or -1 (the last), e.g. 2TU or -1FR.' );
			}
		}
		if ( null !== $count && null !== $until ) {
			RruleError::raise( RruleError::COUNT_AND_UNTIL, 'A rule ends by COUNT or by UNTIL, not both.' );
		}
		if ( null !== $count && ( $count < 1 || $count > self::MAX_COUNT ) ) {
			RruleError::raise( RruleError::COUNT, 'COUNT must be between 1 and ' . self::MAX_COUNT . '.' );
		}
		if ( null !== $until ) {
			$until = ( new \DateTimeImmutable( '@' . $until->getTimestamp() ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		}
		return new self( $freq, $interval, $days, $month_day, $month_week, $count, $until );
	}

	public static function parse( string $rule ): ?self {
		$rule = strtoupper( trim( $rule ) );
		if ( str_starts_with( $rule, 'RRULE:' ) ) {
			$rule = trim( substr( $rule, 6 ) );
		}
		$rule = rtrim( $rule, ';' );
		if ( '' === $rule ) {
			return null;
		}
		$parts = array();
		foreach ( explode( ';', $rule ) as $part ) {
			if ( ! preg_match( '/^\s*([A-Z]+)\s*=\s*([A-Z0-9,+\-]+)\s*$/', $part, $m ) ) {
				RruleError::raise( RruleError::SYNTAX, 'Each part of a rule is KEY=VALUE, separated by semicolons.' );
			}
			if ( isset( $parts[ $m[1] ] ) ) {
				RruleError::raise( RruleError::DUPLICATE, $m[1] . ' appears twice.' );
			}
			$parts[ $m[1] ] = $m[2];
		}
		$known = array( 'FREQ', 'INTERVAL', 'BYDAY', 'BYMONTHDAY', 'COUNT', 'UNTIL', 'WKST' );
		$other = array_diff( array_keys( $parts ), $known );
		if ( array() !== $other ) {
			RruleError::raise( RruleError::UNSUPPORTED, 'Not supported: ' . implode( ', ', $other ) . '.' );
		}
		if ( isset( $parts['WKST'] ) && 'MO' !== $parts['WKST'] ) {
			RruleError::raise( RruleError::UNSUPPORTED, 'Weeks start on Monday (WKST=MO).' );
		}
		if ( ! isset( $parts['FREQ'] ) ) {
			RruleError::raise( RruleError::FREQ, 'FREQ is required.' );
		}
		$interval = 1;
		if ( isset( $parts['INTERVAL'] ) ) {
			$interval = self::number( $parts['INTERVAL'], RruleError::INTERVAL, 'INTERVAL' );
		}
		$weekdays   = array();
		$month_week = null;
		if ( isset( $parts['BYDAY'] ) ) {
			if ( self::MONTHLY === $parts['FREQ'] ) {
				if ( ! preg_match( '/^(-1|\+?[1-4])(MO|TU|WE|TH|FR|SA|SU)$/', $parts['BYDAY'], $m ) ) {
					RruleError::raise( RruleError::BYDAY, 'A MONTHLY BYDAY is one weekday in week 1, 2, 3, 4 or -1 (the last), e.g. 2TU or -1FR.' );
				}
				$month_week = (int) $m[1];
				$weekdays   = array( $m[2] );
			} else {
				$weekdays = explode( ',', $parts['BYDAY'] );
			}
		}
		$month_day = isset( $parts['BYMONTHDAY'] ) ? self::number( $parts['BYMONTHDAY'], RruleError::BYMONTHDAY, 'BYMONTHDAY' ) : null;
		$count     = isset( $parts['COUNT'] ) ? self::number( $parts['COUNT'], RruleError::COUNT, 'COUNT' ) : null;
		$until     = null;
		if ( isset( $parts['UNTIL'] ) ) {
			$until = \DateTimeImmutable::createFromFormat( '!' . self::UNTIL_FORMAT, $parts['UNTIL'], new \DateTimeZone( 'UTC' ) );
			if ( false === $until || $until->format( self::UNTIL_FORMAT ) !== $parts['UNTIL'] ) {
				RruleError::raise( RruleError::UNTIL, 'UNTIL is a UTC time written YYYYMMDDTHHMMSSZ, e.g. 20261231T235959Z.' );
			}
		}
		return self::create( $parts['FREQ'], $interval, $weekdays, $month_day, $month_week, $count, $until );
	}

	public static function normalise( string $rule ): string {
		$parsed = self::parse( $rule );
		return null === $parsed ? '' : $parsed->build();
	}

	public function build(): string {
		$parts = array( 'FREQ=' . $this->freq );
		if ( $this->interval > 1 ) {
			$parts[] = 'INTERVAL=' . $this->interval;
		}
		if ( null !== $this->month_week ) {
			$parts[] = 'BYDAY=' . $this->month_week . $this->weekdays[0];
		} elseif ( array() !== $this->weekdays ) {
			$parts[] = 'BYDAY=' . implode( ',', $this->weekdays );
		}
		if ( null !== $this->month_day ) {
			$parts[] = 'BYMONTHDAY=' . $this->month_day;
		}
		if ( null !== $this->count ) {
			$parts[] = 'COUNT=' . $this->count;
		}
		if ( null !== $this->until ) {
			$parts[] = 'UNTIL=' . $this->until->format( self::UNTIL_FORMAT );
		}
		return implode( ';', $parts );
	}

	public function is_finite(): bool {
		return null !== $this->count || null !== $this->until;
	}

	public function to_array(): array {
		return array(
			'freq'       => strtolower( $this->freq ),
			'interval'   => $this->interval,
			'weekdays'   => $this->weekdays,
			'month_day'  => $this->month_day,
			'month_week' => $this->month_week,
			'count'      => $this->count,
			'until'      => null === $this->until ? null : $this->until->format( 'Y-m-d H:i:s' ),
		);
	}

	private static function number( string $value, string $reason, string $name ): int {
		if ( ! preg_match( '/^\+?\d{1,4}$/', $value ) ) {
			RruleError::raise( $reason, $name . ' must be a positive whole number.' );
		}
		return (int) ltrim( $value, '+' );
	}
}
