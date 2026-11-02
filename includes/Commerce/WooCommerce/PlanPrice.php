<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Data\Db;
use RoosterLMS\Plans\Plan;
use RoosterLMS\Plans\PlanPeriod;

defined( 'ABSPATH' ) || exit;

final class PlanPrice {

	public const FILTER = 'rooster_lms_plan_prices';

	public const OFFERS = 'rooster_lms_plan_offers';

	public const CACHE_OPTION = 'rooster_lms_plan_prices';

	public const CACHE_TTL = DAY_IN_SECONDS;

	public const SLOTS = 8;

	private static ?array $lines = null;

	private static array $data = array();

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( self::FILTER, array( self::class, 'prices' ), 10, 2 );
		add_filter( self::OFFERS, array( self::class, 'offers' ), 10, 2 );
		add_action( 'rooster_lms_plan_changed', array( self::class, 'forget' ) );
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_update_product_variation', 'woocommerce_delete_product', 'woocommerce_trash_product', 'woocommerce_delete_product_variation', 'woocommerce_tax_rate_added', 'woocommerce_tax_rate_updated', 'woocommerce_tax_rate_deleted' ) as $hook ) {
			add_action( $hook, array( self::class, 'flush' ), 10, 0 );
		}
	}

	public static function prices( $prices, $plans = array() ): array {
		$prices = is_array( $prices ) ? $prices : array();
		foreach ( is_array( $plans ) ? $plans : array() as $plan ) {
			if ( ! $plan instanceof Plan || isset( $prices[ $plan->id ] ) ) {
				continue;
			}
			$html = self::product_price_html( $plan );
			if ( null !== $html ) {
				$prices[ $plan->id ] = $html;
			}
		}
		return $prices;
	}

	public static function product_price_html( Plan $plan ): ?string {
		self::prime();
		return isset( self::$data[ $plan->id ] ) ? self::$data[ $plan->id ]['html'] : null;
	}

	private static function html_of( \WC_Product $product ): string {
		$args = array();
		if ( ! $product->is_type( 'variable' ) && '' !== (string) $product->get_regular_price() ) {
			$args['price'] = $product->is_on_sale() ? (string) $product->get_sale_price() : (string) $product->get_regular_price();
		}
		return wc_price( (float) wc_get_price_to_display( $product, $args ) ) . $product->get_price_suffix();
	}

	public static function offers( $offers, $plans = array() ): array {
		$offers = is_array( $offers ) ? $offers : array();
		self::prime();
		foreach ( is_array( $plans ) ? $plans : array() as $plan ) {
			if ( ! $plan instanceof Plan || isset( $offers[ $plan->id ] ) ) {
				continue;
			}
			if ( isset( self::$data[ $plan->id ] ) ) {
				$offers[ $plan->id ] = self::$data[ $plan->id ]['offer'];
			}
		}
		return $offers;
	}

	public static function offer_of( \WC_Product $product ): array {
		$now  = \RoosterLMS\Core\Clock::timestamp();
		$from = $product->get_date_on_sale_from();
		$to   = $product->get_date_on_sale_to();
		$next = 0;
		$changes = array(
			$from instanceof \WC_DateTime ? $from->getTimestamp() : 0,
			$to instanceof \WC_DateTime ? $to->getTimestamp() + 1 : 0,
		);
		foreach ( $changes as $time ) {
			if ( $time > $now && ( 0 === $next || $time < $next ) ) {
				$next = $time;
			}
		}
		$on  = $product->is_on_sale();
		$was = '';
		if ( $on ) {
			list( $regular, $current ) = self::regular_and_current( $product );
			$was = $regular > 0 && $regular > $current ? wc_price( $regular ) . $product->get_price_suffix() : '';
		}
		return array(
			'was_html' => $was,
			'ends_at'  => $on && $to instanceof \WC_DateTime && ! $product->is_type( 'variable' ) ? gmdate( 'Y-m-d H:i:s', $to->getTimestamp() ) : '',
			'on'       => $on,
			'next'     => $next,
		);
	}

	private static function regular_and_current( \WC_Product $product ): array {
		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_variation_prices' ) ) {
			$prices = $product->get_variation_prices( true );
			$now    = is_array( $prices['price'] ?? null ) ? $prices['price'] : array();
			if ( array() === $now ) {
				return array( 0.0, 0.0 );
			}
			asort( $now );
			$id = array_key_first( $now );
			return array( (float) ( $prices['regular_price'][ $id ] ?? 0 ), (float) $now[ $id ] );
		}
		$price = $product->is_on_sale() ? (string) $product->get_sale_price() : (string) $product->get_regular_price();
		return array(
			(float) wc_get_price_to_display( $product, array( 'price' => (string) $product->get_regular_price() ) ),
			(float) wc_get_price_to_display( $product, array( 'price' => $price ) ),
		);
	}

	public static function price( Plan $plan ): ?array {
		$amount = self::product_price_html( $plan );
		if ( null !== $amount ) {
			$amount = (string) $amount;
		} elseif ( null !== $plan->display_price_minor ) {
			$amount = self::own_price_html( $plan->display_price_minor, $plan->currency );
		} else {
			return null;
		}
		return array(
			'amount_html' => $amount,
			'period'      => self::period( $plan->period, $plan->period_count ),
		);
	}

	public static function own_price_html( int $minor, string $currency ): string {
		$amount   = $minor / 100;
		$included = wc_prices_include_tax();
		$display  = (string) get_option( 'woocommerce_tax_display_shop', 'excl' );
		if ( wc_tax_enabled() && class_exists( 'WC_Tax' ) ) {
			$rates = \WC_Tax::get_base_tax_rates( '' );
			if ( $included && 'excl' === $display ) {
				$amount -= array_sum( \WC_Tax::calc_tax( $amount, $rates, true ) );
			} elseif ( ! $included && 'incl' === $display ) {
				$amount += array_sum( \WC_Tax::calc_tax( $amount, $rates, false ) );
			}
		}
		$suffix = trim( (string) get_option( 'woocommerce_price_display_suffix', '' ) );
		$suffix = trim( (string) preg_replace( '/\{price_(?:including|excluding)_tax\}/', '', $suffix ) );
		$args   = '' !== $currency ? array( 'currency' => strtoupper( $currency ) ) : array();
		return wc_price( $amount, $args ) . ( '' !== $suffix && wc_tax_enabled() ? ' <small class="woocommerce-price-suffix">' . esc_html( $suffix ) . '</small>' : '' );
	}

	public static function period( PlanPeriod $period, int $count ): string {
		$count = max( 1, $count );
		return match ( $period ) {
			PlanPeriod::ONE_OFF => '',
			/* translators: %d: number of months (2 or more). */
			PlanPeriod::MONTH   => 1 === $count ? __( 'per month', 'rooster-lms' ) : sprintf( _n( 'every %d month', 'every %d months', $count, 'rooster-lms' ), $count ),
			/* translators: %d: number of years (2 or more). */
			PlanPeriod::YEAR    => 1 === $count ? __( 'per year', 'rooster-lms' ) : sprintf( _n( 'every %d year', 'every %d years', $count, 'rooster-lms' ), $count ),
		};
	}

	public static function prime(): void {
		if ( null !== self::$lines ) {
			return;
		}
		self::$lines = array();
		self::$data  = array();
		global $wpdb;
		$rows  = Db::rows( 'SELECT o.*, p.post_modified_gmt AS rl_modified, p.post_status AS rl_status FROM %i o LEFT JOIN %i p ON p.ID = IF( o.variation_id > 0, o.variation_id, o.product_id ) WHERE o.target_type = %d AND o.state = %d ORDER BY o.target_id, o.variation_id DESC, o.id', Db::table( 'offers' ), $wpdb->posts, OfferTarget::PLAN->value, OfferState::ACTIVE->value );
		$stamp = array();
		foreach ( $rows as $row ) {
			$offer = Offer::from_row( $row );
			if ( ! isset( self::$lines[ $offer->target_id ] ) ) {
				$line                             = $offer->variation_id > 0 ? $offer->variation_id : $offer->product_id;
				self::$lines[ $offer->target_id ] = $line;
				$stamp[ $offer->target_id ]       = $line . '|' . (string) ( $row['rl_modified'] ?? '' ) . '|' . (string) ( $row['rl_status'] ?? '' );
			}
		}
		if ( array() === self::$lines ) {
			return;
		}
		$key    = md5( (string) wp_json_encode( array( $stamp, self::display_settings(), self::viewer_context() ) ) );
		$now    = \RoosterLMS\Core\Clock::timestamp();
		$cached = get_option( self::CACHE_OPTION, array() );
		$cached = is_array( $cached ) ? $cached : array();
		$valid  = self::entries( $cached, $now );
		if ( isset( $valid[ $key ] ) ) {
			self::$data = $valid[ $key ]['plans'];
			return;
		}
		$ids      = array_values( array_unique( self::$lines ) );
		$products = array();
		$found    = wc_get_products(
			array(
				'include' => $ids,
				'type'    => array_merge( array_keys( wc_get_product_types() ), array( 'variation' ) ),
				'status'  => array( 'publish', 'private' ),
				'limit'   => count( $ids ),
			)
		);
		foreach ( is_array( $found ) ? $found : array() as $product ) {
			if ( $product instanceof \WC_Product ) {
				$products[ (int) $product->get_id() ] = $product;
			}
		}
		$until = $now + self::CACHE_TTL;
		foreach ( self::$lines as $plan_id => $line ) {
			$product = $products[ $line ] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$offer                  = self::offer_of( $product );
			self::$data[ $plan_id ] = array(
				'html'  => self::html_of( $product ),
				'offer' => $offer,
			);
			if ( $offer['next'] > $now ) {
				$until = min( $until, (int) $offer['next'] );
			}
		}
		update_option(
			self::CACHE_OPTION,
			array(
				'key'    => $key,
				'until'  => $until,
				'plans'  => self::$data,
				'others' => array_slice( $valid, 0, self::SLOTS - 1, true ),
			),
			true
		);
	}

	private static function entries( array $cached, int $now ): array {
		$list = array();
		if ( is_string( $cached['key'] ?? null ) ) {
			$list[ $cached['key'] ] = $cached;
		}
		foreach ( is_array( $cached['others'] ?? null ) ? $cached['others'] : array() as $key => $entry ) {
			if ( is_string( $key ) && ! isset( $list[ $key ] ) ) {
				$list[ $key ] = $entry;
			}
		}
		$out = array();
		foreach ( $list as $key => $entry ) {
			if ( is_array( $entry ) && is_array( $entry['plans'] ?? null ) && $now < (int) ( $entry['until'] ?? 0 ) ) {
				$out[ $key ] = array(
					'until' => (int) $entry['until'],
					'plans' => $entry['plans'],
				);
			}
		}
		return $out;
	}

	public static function viewer_context(): string {
		if ( ! function_exists( 'wc_tax_enabled' ) || ! wc_tax_enabled() || ! class_exists( '\WC_Tax' ) || ! function_exists( 'WC' ) ) {
			return '';
		}
		$customer = isset( WC()->customer ) && WC()->customer instanceof \WC_Customer ? WC()->customer : null;
		$exempt   = null !== $customer && (bool) $customer->get_is_vat_exempt();
		$location = array_map( 'strval', array_values( (array) \WC_Tax::get_tax_location( '', $customer ) ) );
		$base     = array( (string) WC()->countries->get_base_country(), (string) WC()->countries->get_base_state(), (string) WC()->countries->get_base_postcode(), (string) WC()->countries->get_base_city() );
		if ( ! $exempt && $location === $base ) {
			return '';
		}
		return md5( (string) wp_json_encode( array( $location, $exempt ) ) );
	}

	public static function grid_context(): string {
		return md5( (string) wp_json_encode( array( self::display_settings(), self::viewer_context() ) ) );
	}

	private static function display_settings(): array {
		$out = array( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' );
		foreach ( array( 'woocommerce_currency_pos', 'woocommerce_price_thousand_sep', 'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals', 'woocommerce_calc_taxes', 'woocommerce_prices_include_tax', 'woocommerce_tax_display_shop', 'woocommerce_price_display_suffix', 'woocommerce_tax_based_on', 'woocommerce_default_country' ) as $option ) {
			$out[] = get_option( $option, '' );
		}
		$out[] = (bool) apply_filters( 'woocommerce_adjust_non_base_location_prices', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's filter.
		return $out;
	}

	public static function flush(): void {
		self::forget();
		\RoosterLMS\Blocks\Render\PlansData::flush();
		$cached = get_option( self::CACHE_OPTION, array() );
		if ( is_array( $cached ) && array() !== $cached ) {
			update_option( self::CACHE_OPTION, array(), true );
		}
	}

	public static function forget(): void {
		self::$lines = null;
		self::$data  = array();
	}
}
