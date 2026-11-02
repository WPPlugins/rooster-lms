<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Orgs\StaffStatus;

defined( 'ABSPATH' ) || exit;

final class FieldParsers {

	public const DATE_MIN = '1900-01-01';
	public const DATE_MAX = '2100-12-31';

	public const PLACES = 4;
	public const DIGITS = 12;

	private const DECIMAL_COMMA = array( 'el', 'de', 'fr', 'es', 'it', 'pt', 'nl', 'ru', 'pl', 'tr', 'cs', 'sk', 'sl', 'hr', 'sr', 'bg', 'ro', 'hu', 'da', 'sv', 'nb', 'nn', 'no', 'fi', 'et', 'lv', 'lt', 'uk', 'be', 'ca', 'gl', 'eu', 'id', 'vi', 'az', 'ka', 'kk', 'sq', 'mk', 'bs', 'is' );

	public static function canonical( FieldDef $def, $raw, string $lang = '', bool $date1904 = false ): string|false|null {
		switch ( $def->kind ) {
			case 'number':
				return self::number( $raw, $lang );
			case 'date':
				return self::date( $raw, $def, $date1904 );
			case 'text':
				$text = trim( (string) preg_replace( '/[\x00-\x1F]+/u', '', self::text( $raw ) ) );
				if ( '' === $text ) {
					return null;
				}
				return mb_strlen( $text, 'UTF-8' ) > max( 1, min( FieldDef::TEXT_MAX, $def->max ) ) ? false : FieldValues::clean( $text );
			default:
				$text = trim( self::text( $raw ) );
				return '' === $text ? null : $text;
		}
	}

	public static function date( $raw, ?FieldDef $def = null, bool $date1904 = false ): string|false|null {
		$min = null !== $def && '' !== $def->min_date ? max( self::DATE_MIN, $def->min_date ) : self::DATE_MIN;
		$max = null !== $def && '' !== $def->max_date ? min( self::DATE_MAX, $def->max_date ) : self::DATE_MAX;
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		if ( is_int( $raw ) || is_float( $raw ) ) {
			$date = self::from_serial( (float) $raw, $date1904 );
		} else {
			$date = self::date_text( trim( (string) $raw ), $date1904 );
			if ( null === $date ) {
				return null;
			}
		}
		return false !== $date && $date >= $min && $date <= $max ? $date : false;
	}

	private static function date_text( string $s, bool $date1904 ): string|false|null {
		if ( '' === $s ) {
			return null;
		}
		if ( 1 === preg_match( '/^\d{5}(\.\d+)?$/', $s ) ) {
			return self::from_serial( (float) $s, $date1904 );
		}
		if ( 1 === preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/', $s, $m ) ) {
			return self::ymd( (int) $m[1], (int) $m[2], (int) $m[3] );
		}
		if ( 1 === preg_match( '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d+)$/', $s, $m ) ) {
			return 4 === strlen( $m[3] ) ? self::ymd( (int) $m[3], (int) $m[2], (int) $m[1] ) : false;
		}
		$tokens = preg_split( '/[\s,]+/u', $s, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $tokens ) || 3 !== count( $tokens ) || 1 !== preg_match( '/^\d{4}$/', (string) end( $tokens ) ) ) {
			return false;
		}
		$year     = (int) end( $tokens );
		$leap     = 0 === $year % 4 && ( 0 !== $year % 100 || 0 === $year % 400 );
		$stand_in = $leap ? 2024 : 2023;
		$parsed   = StaffStatus::parse_date( $tokens[0] . ' ' . $tokens[1] . ' ' . $stand_in );
		if ( ! is_string( $parsed ) ) {
			return false;
		}
		return self::ymd( $year, (int) substr( $parsed, 5, 2 ), (int) substr( $parsed, 8, 2 ) );
	}

	private static function from_serial( float $serial, bool $date1904 ): string|false {
		if ( ! is_finite( $serial ) || $serial < ( $date1904 ? 0 : 1 ) || $serial > 2958465 ) {
			return false;
		}
		$days = (int) floor( $serial );
		if ( $date1904 ) {
			$base = gmmktime( 0, 0, 0, 1, 1, 1904 );
		} else {
			if ( 60 === $days ) {
				return false;
			}
			$base = $days < 60 ? gmmktime( 0, 0, 0, 12, 31, 1899 ) : gmmktime( 0, 0, 0, 12, 30, 1899 );
		}
		return gmdate( 'Y-m-d', $base + $days * DAY_IN_SECONDS );
	}

	private static function ymd( int $y, int $m, int $d ): string|false {
		return $y >= 1000 && $y <= 9999 && checkdate( $m, $d, $y ) ? sprintf( '%04d-%02d-%02d', $y, $m, $d ) : false;
	}

	public static function number( $raw, string $lang = '' ): string|false|null {
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		if ( is_int( $raw ) ) {
			return abs( $raw ) < 10 ** self::DIGITS ? (string) $raw : false;
		}
		if ( is_float( $raw ) ) {
			if ( ! is_finite( $raw ) || abs( $raw ) >= 10 ** self::DIGITS ) {
				return false;
			}
			return self::tidy( number_format( round( $raw, self::PLACES ), self::PLACES, '.', '' ) );
		}
		$s = (string) preg_replace( '/[\s\x{00A0}\x{202F}\x{2009}\']+/u', '', (string) $raw );
		if ( '' === $s ) {
			return null;
		}
		$sign = '';
		if ( '+' === $s[0] || '-' === $s[0] ) {
			$sign = '-' === $s[0] ? '-' : '';
			$s    = substr( $s, 1 );
		} elseif ( str_starts_with( $s, "\u{2212}" ) ) {
			$sign = '-';
			$s    = substr( $s, strlen( "\u{2212}" ) );
		}
		if ( '' === $s || 1 !== preg_match( '/^[0-9.,]+$/', $s ) ) {
			return false;
		}
		$dots   = substr_count( $s, '.' );
		$commas = substr_count( $s, ',' );
		if ( $dots > 0 && $commas > 0 ) {
			$decimal   = strrpos( $s, '.' ) > strrpos( $s, ',' ) ? '.' : ',';
			$thousands = '.' === $decimal ? ',' : '.';
			if ( 1 !== substr_count( $s, $decimal ) ) {
				return false;
			}
		} elseif ( 1 === $commas ) {
			$decimal   = self::decimal_comma( $lang ) ? ',' : '';
			$thousands = '' === $decimal ? ',' : '';
		} elseif ( 1 === $dots ) {
			$decimal   = '.';
			$thousands = '';
		} else {
			$decimal   = '';
			$thousands = $dots > 0 ? '.' : ( $commas > 0 ? ',' : '' );
		}
		$parts = '' === $decimal ? array( $s ) : explode( $decimal, $s, 2 );
		$int   = $parts[0];
		$frac  = $parts[1] ?? '';
		if ( '' !== $thousands && str_contains( $int, $thousands ) ) {
			if ( 1 !== preg_match( '/^\d{1,3}(' . preg_quote( $thousands, '/' ) . '\d{3})+$/', $int ) ) {
				return false;
			}
			$int = str_replace( $thousands, '', $int );
		}
		if ( ( '' === $int && '' === $frac ) || 1 !== preg_match( '/^\d*$/', $int ) || 1 !== preg_match( '/^\d*$/', $frac ) ) {
			return false;
		}
		$frac = rtrim( $frac, '0' );
		$int  = ltrim( $int, '0' );
		if ( strlen( $frac ) > self::PLACES || strlen( $int ) > self::DIGITS ) {
			return false;
		}
		$out = ( '' === $int ? '0' : $int ) . ( '' === $frac ? '' : '.' . $frac );
		return '0' === $out ? '0' : $sign . $out;
	}

	private static function tidy( string $fixed ): string {
		$out = str_contains( $fixed, '.' ) ? rtrim( rtrim( $fixed, '0' ), '.' ) : $fixed;
		return in_array( $out, array( '-0', '' ), true ) ? '0' : $out;
	}

	public static function decimal_comma( string $lang = '' ): bool {
		$lang = '' === $lang ? (string) Switcher::current() : $lang;
		return in_array( strtolower( Language::primary( $lang ) ), self::DECIMAL_COMMA, true );
	}

	private static function text( $raw ): string {
		if ( is_float( $raw ) ) {
			return self::tidy( number_format( $raw, self::PLACES, '.', '' ) );
		}
		return null === $raw ? '' : (string) $raw;
	}
}
