<?php

namespace RoosterLMS\Plans;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class PlanOffer {

	public const KEYS = array( 'badge_text', 'compare_price_minor', 'offer_ends_at' );

	public const BADGE_MAX = 40;

	public const GROUP = 'Rooster LMS: plans';

	public const FIELD = 'badge';

	public static function badge_text( Plan $plan ): string {
		$text = $plan->settings['badge_text'] ?? '';
		return is_string( $text ) ? $text : '';
	}

	public static function compare_minor( Plan $plan ): ?int {
		$value = $plan->settings['compare_price_minor'] ?? null;
		return is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : null;
	}

	public static function ends_at( Plan $plan ): string {
		$value = $plan->settings['offer_ends_at'] ?? '';
		return is_string( $value ) && null !== self::timestamp( $value ) ? $value : '';
	}

	public static function timestamp( string $utc ): ?int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $utc ) ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );
		return false === $time || $time->format( 'Y-m-d H:i:s' ) !== $utc ? null : $time->getTimestamp();
	}

	public static function local_to_utc( string $local ): ?string {
		$local = trim( str_replace( 'T', ' ', $local ) );
		if ( '' === $local ) {
			return '';
		}
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $local ) ) {
			$local .= ':00';
		}
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $local ) ) {
			return null;
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $local, wp_timezone() );
		$errs = \DateTimeImmutable::getLastErrors();
		if ( false === $time || ( is_array( $errs ) && ( $errs['warning_count'] > 0 || $errs['error_count'] > 0 ) ) ) {
			return null;
		}
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function utc_to_local_input( string $utc ): string {
		$time = self::timestamp( $utc );
		return null === $time ? '' : (string) wp_date( 'Y-m-d\TH:i', $time );
	}

	public static function ends_text( int $timestamp ): string {
		$date = (string) wp_date( (string) get_option( 'date_format' ), $timestamp );
		if ( '23:59' !== wp_date( 'H:i', $timestamp ) ) {
			/* translators: 1: date, 2: time (the site's formats and time zone). */
			$date = sprintf( __( '%1$s, %2$s', 'rooster-lms' ), $date, (string) wp_date( (string) get_option( 'time_format' ), $timestamp ) );
		}
		/* translators: %s: the date (and time) the special offer ends. */
		return sprintf( __( 'Offer ends on %s', 'rooster-lms' ), $date );
	}

	public static function clean( array $settings, ?int $display_minor ): array {
		if ( array_key_exists( 'badge_text', $settings ) ) {
			$text = is_scalar( $settings['badge_text'] ) ? trim( sanitize_text_field( (string) $settings['badge_text'] ) ) : '';
			if ( mb_strlen( $text ) > self::BADGE_MAX ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'badge_text' ) );
			}
			$settings['badge_text'] = $text;
			if ( '' === $text ) {
				unset( $settings['badge_text'] );
			}
		}
		if ( array_key_exists( 'compare_price_minor', $settings ) ) {
			$value = $settings['compare_price_minor'];
			if ( null === $value || '' === $value ) {
				unset( $settings['compare_price_minor'] );
			} else {
				if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'compare_price' ) );
				}
				$value = (int) $value;
				if ( $value <= 0 || $value > 999999999999 || null === $display_minor || $value <= $display_minor ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'compare_price' ) );
				}
				$settings['compare_price_minor'] = $value;
			}
		}
		if ( array_key_exists( 'offer_ends_at', $settings ) ) {
			$value = $settings['offer_ends_at'];
			if ( null === $value || '' === $value ) {
				unset( $settings['offer_ends_at'] );
			} elseif ( ! is_string( $value ) || null === self::timestamp( $value ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'offer_ends_at' ) );
			}
		}
		return $settings;
	}

	public static function string_name( int $plan_id ): string {
		return Strings::string_name( TextObject::PLAN, $plan_id, self::FIELD );
	}

	public static function register( Plan $plan, string $previous = '' ): void {
		$text = self::badge_text( $plan );
		if ( '' === $text || $text === $previous ) {
			return;
		}
		Services::strings()->register( TextObject::PLAN, $plan->id, $text, self::FIELD, $previous );
	}

	public static function badge_texts( array $plans, string $lang ): array {
		$out = array();
		$own = array();
		foreach ( $plans as $plan ) {
			$out[ $plan->id ] = PlanBadge::NONE === $plan->badge ? '' : \RoosterLMS\S1b\PlanLinks::badge( $plan->badge );
			$text             = self::badge_text( $plan );
			if ( PlanBadge::NONE !== $plan->badge && '' !== $text ) {
				$own[ $plan->id ] = $text;
			}
		}
		if ( array() !== $own && '' !== $lang && ! Strings::writes_stored( $lang ) ) {
			$own = Services::strings()->translate_many( TextObject::PLAN, $own, $lang, self::FIELD );
		}
		foreach ( $own as $id => $text ) {
			$out[ $id ] = (string) $text;
		}
		return $out;
	}
}
