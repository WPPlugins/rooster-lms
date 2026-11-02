<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Format {

	public static function percent( int $p ): string {
		self::ensure_locale();
		/* translators: %s: a number, e.g. 33. Keep the double percent sign: it prints one percent sign. */
		return sprintf( __( '%s%%', 'rooster-lms' ), number_format_i18n( $p ) );
	}

	public static function number( int $n ): string {
		self::ensure_locale();
		return number_format_i18n( $n );
	}

	public static function ensure_locale(): void {
		$locale = $GLOBALS['wp_locale'] ?? null;
		if ( ! $locale instanceof \WP_Locale ) {
			$GLOBALS['wp_locale'] = new \WP_Locale(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WPML ST may leave it unset (WP-15).
			return;
		}
		if ( isset( $locale->number_format['decimal_point'], $locale->number_format['thousands_sep'] ) ) {
			return;
		}
		$locale->is_rtl();
		if ( ! isset( $locale->number_format['decimal_point'], $locale->number_format['thousands_sep'] ) ) {
			$GLOBALS['wp_locale'] = new \WP_Locale(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- an empty locale (see above).
		}
	}

	public const ADMIN_DATE     = 'd/m/Y';
	public const ADMIN_DATETIME = 'd/m/Y H:i';
	public const ADMIN_TIME     = 'H:i';

	private static ?bool $admin_dates = null;

	public static function admin_dates( ?bool $on ): void {
		self::$admin_dates = $on;
	}

	public static function admin_look(): bool {
		return self::$admin_dates ?? ( is_admin() && ! wp_doing_ajax() );
	}

	public static function date_format(): string {
		return self::admin_look() ? self::ADMIN_DATE : (string) get_option( 'date_format' );
	}

	public static function time_format(): string {
		return self::admin_look() ? self::ADMIN_TIME : (string) get_option( 'time_format' );
	}

	public static function datetime_format(): string {
		return self::admin_look() ? self::ADMIN_DATETIME : (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );
	}

	public static function date( ?string $utc, string $format = '' ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$time = strtotime( $utc . ' UTC' );
		if ( false === $time ) {
			return '';
		}
		$result = wp_date( self::resolve_format( $format ), $time );
		return is_string( $result ) ? $result : '';
	}

	public static function datetime( ?string $utc ): string {
		return self::date( $utc, self::datetime_format() );
	}

	private static function resolve_format( string $format ): string {
		$date = (string) get_option( 'date_format' );
		$time = (string) get_option( 'time_format' );
		if ( '' === $format || $date === $format ) {
			return self::date_format();
		}
		if ( ! self::admin_look() ) {
			return $format;
		}
		if ( $time === $format ) {
			return self::ADMIN_TIME;
		}
		if ( '' !== $date && '' !== $time && false !== strpos( $format, $date ) && false !== strpos( $format, $time ) ) {
			return self::ADMIN_DATETIME;
		}
		return $format;
	}
}
