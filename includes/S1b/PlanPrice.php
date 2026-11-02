<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Core\Clock;
use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanKind;
use RoosterLMS\Plans\PlanOffer;
use RoosterLMS\Plans\PlanPeriod;

defined( 'ABSPATH' ) || exit;

final class PlanPrice {

	private const SYMBOLS = array(
		'EUR' => '€',
		'USD' => '$',
		'GBP' => '£',
		'CHF' => 'CHF',
	);

	public static function prices( array $plans ): array {
		return array_map( static fn( array $d ): string => $d['html'], self::details( $plans ) );
	}

	public static function details( array $plans ): array {
		$plans = array_values( array_filter( $plans, static fn( $p ): bool => $p instanceof Plan ) );
		if ( array() === $plans ) {
			return array();
		}
		$mapped = apply_filters( 'rooster_lms_plan_prices', array(), $plans );
		$mapped = is_array( $mapped ) ? $mapped : array();
		$offers = array();
		$ids    = array_values( array_filter( array_map( static fn( Plan $p ): int => $p->id, $plans ), static fn( int $id ): bool => isset( $mapped[ $id ] ) && is_string( $mapped[ $id ] ) ) );
		if ( array() !== $ids ) {
			$offers = apply_filters( 'rooster_lms_plan_offers', array(), array_values( array_filter( $plans, static fn( Plan $p ): bool => in_array( $p->id, $ids, true ) ) ) );
			$offers = is_array( $offers ) ? $offers : array();
		}
		$out = array();
		foreach ( $plans as $plan ) {
			$is_mapped = in_array( $plan->id, $ids, true );
			$html      = $is_mapped ? $mapped[ $plan->id ] : self::display( $plan );
			$html             = apply_filters( 'rooster_lms_plan_price_html', $html, $plan );
			$out[ $plan->id ] = array(
				'html'   => is_string( $html ) ? $html : '',
				'mapped' => $is_mapped,
				'offer'  => $is_mapped ? self::product_offer( $offers[ $plan->id ] ?? null ) : self::manual_offer( $plan ),
			);
		}
		return $out;
	}

	public static function manual_offer( Plan $plan ): ?array {
		$compare = PlanOffer::compare_minor( $plan );
		$was     = null !== $compare && null !== $plan->display_price_minor && $compare > $plan->display_price_minor ? self::money( $compare, $plan->currency ) : '';
		$ends_at = PlanOffer::ends_at( $plan );
		$ends_ts = '' !== $ends_at ? (int) PlanOffer::timestamp( $ends_at ) : 0;
		if ( '' === $was && 0 === $ends_ts ) {
			return null;
		}
		return array(
			'was_html' => $was,
			'ends_at'  => $ends_at,
			'ends_ts'  => $ends_ts,
			'source'   => 'manual',
			'on'       => true,
			'next'     => $ends_ts > Clock::timestamp() ? $ends_ts : 0,
		);
	}

	private static function product_offer( $answer ): ?array {
		if ( ! is_array( $answer ) ) {
			return null;
		}
		$ends_at = is_string( $answer['ends_at'] ?? null ) && null !== PlanOffer::timestamp( $answer['ends_at'] ) ? $answer['ends_at'] : '';
		return array(
			'was_html' => is_string( $answer['was_html'] ?? null ) ? $answer['was_html'] : '',
			'ends_at'  => $ends_at,
			'ends_ts'  => '' !== $ends_at ? (int) PlanOffer::timestamp( $ends_at ) : 0,
			'source'   => 'product',
			'on'       => ! empty( $answer['on'] ),
			'next'     => max( 0, (int) ( $answer['next'] ?? 0 ) ),
		);
	}

	public static function display( Plan $plan ): string {
		if ( null === $plan->display_price_minor ) {
			return '';
		}
		return self::money( $plan->display_price_minor, $plan->currency );
	}

	public static function money( int $minor, string $currency ): string {
		$amount = $minor / 100;
		if ( self::woocommerce() ) {
			return self::woocommerce_price( $amount, $currency );
		}
		$currency = '' !== $currency ? $currency : 'EUR';
		$number   = number_format_i18n( $amount, floor( $amount ) === $amount ? 0 : 2 );
		$symbol   = self::SYMBOLS[ $currency ] ?? $currency;
		return '<span class="rooster-lms-plan__money">' . esc_html( 'CHF' === $symbol || ! isset( self::SYMBOLS[ $currency ] ) ? $number . ' ' . $symbol : $symbol . $number ) . '</span>';
	}

	public static function period_text( Plan $plan ): string {
		$n = max( 1, $plan->period_count );
		return match ( $plan->period ) {
			PlanPeriod::ONE_OFF => '',
			/* translators: %s: number of months (shown only when more than 1). */
			PlanPeriod::MONTH => 1 === $n ? __( '/ month', 'rooster-lms' ) : sprintf( _n( '/ %s month', '/ %s months', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			/* translators: %s: number of years (shown only when more than 1). */
			PlanPeriod::YEAR => 1 === $n ? __( '/ year', 'rooster-lms' ) : sprintf( _n( '/ %s year', '/ %s years', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
		};
	}

	public static function term_text( Plan $plan ): string {
		$n = max( 1, $plan->period_count );
		return match ( $plan->period ) {
			PlanPeriod::ONE_OFF => __( 'One-off (no end)', 'rooster-lms' ),
			/* translators: %s: number of months. */
			PlanPeriod::MONTH => sprintf( _n( '%s month', '%s months', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
			/* translators: %s: number of years. */
			PlanPeriod::YEAR => sprintf( _n( '%s year', '%s years', $n, 'rooster-lms' ), number_format_i18n( $n ) ),
		};
	}

	public static function seats_text( Plan $plan ): string {
		if ( PlanKind::ORGANISATION !== $plan->kind ) {
			return '';
		}
		if ( null === $plan->seat_limit ) {
			return __( 'Unlimited people', 'rooster-lms' );
		}
		/* translators: %s: number of people (seats). */
		return sprintf( _n( 'Up to %s person', 'Up to %s people', $plan->seat_limit, 'rooster-lms' ), number_format_i18n( $plan->seat_limit ) );
	}

	public static function context(): string {
		return self::woocommerce() ? \RoosterLMS\Commerce\WooCommerce\PlanPrice::grid_context() : '';
	}

	public static function per_viewer(): bool {
		return self::woocommerce() && '' !== \RoosterLMS\Commerce\WooCommerce\PlanPrice::viewer_context();
	}

	public static function woocommerce(): bool {
		return function_exists( 'wc_price' ) && function_exists( 'wc_tax_enabled' ) && class_exists( '\WC_Tax' );
	}

	private static function woocommerce_price( float $amount, string $currency ): string {
		$entered_incl = 'yes' === get_option( 'woocommerce_prices_include_tax' );
		$shown_incl   = 'incl' === get_option( 'woocommerce_tax_display_shop' );
		if ( wc_tax_enabled() && $entered_incl !== $shown_incl ) {
			$rates  = \WC_Tax::get_base_tax_rates( '' );
			$taxes  = array_sum( \WC_Tax::calc_tax( $amount, $rates, $entered_incl ) );
			$amount = $entered_incl ? $amount - $taxes : $amount + $taxes;
		}
		$args   = '' !== $currency ? array( 'currency' => $currency ) : array();
		$html   = (string) wc_price( $amount, $args );
		$suffix = (string) get_option( 'woocommerce_price_display_suffix', '' );
		if ( wc_tax_enabled() && '' !== trim( $suffix ) && ! str_contains( $suffix, '{' ) ) {
			$html .= ' <small class="woocommerce-price-suffix">' . esc_html( $suffix ) . '</small>';
		}
		return $html;
	}
}
