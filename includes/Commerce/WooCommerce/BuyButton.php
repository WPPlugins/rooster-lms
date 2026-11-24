<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Blocks\Request as BlocksRequest;
use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Content\EnrolPolicy;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class BuyButton {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_enrol_button_html', array( self::class, 'enrol_button' ), 10, 4 );
		add_filter( 'rooster_lms_buy_button_html', array( self::class, 'buy_button_filter' ), 10, 6 );
		add_filter( 'rooster_lms_catalogue_prices', array( self::class, 'catalogue_prices' ), 10, 2 );
		add_action( 'rooster_lms_live_lesson_copied', array( self::class, 'on_lesson_copied' ), 10, 5 );
	}

	public static function enrol_button( $html, $state = '', $course_id = 0, $user_id = 0 ): string {
		$html = (string) $html;
		if ( ! in_array( (string) $state, array( 'guest', 'unavailable' ), true ) ) {
			return $html;
		}
		$course = Services::course_repo()->get( (int) $course_id );
		if ( null === $course || EnrolPolicy::PURCHASE !== $course->enrol_policy ) {
			return $html;
		}
		$buy = self::html( (int) $course_id, (int) $user_id );
		if ( '' === $buy ) {
			$buy = '<p class="rooster-lms-unavailable">' . esc_html__( 'This course is not on sale at the moment.', 'rooster-lms' ) . '</p>';
		}
		if ( 'guest' === (string) $state ) {
			$buy .= '<a class="rooster-lms-button rooster-lms-button--outline rooster-lms-buy__login" href="' . esc_url( \RoosterLMS\Account\AccountUrls::login_url( BlocksRequest::url() ) ) . '">' . esc_html__( 'Already bought it? Log in', 'rooster-lms' ) . '</a>';
		}
		return $buy;
	}

	public static function buy_button_filter( $html, $course_id = 0, $unit_id = 0, $user_id = 0, $occurrence_id = 0, $window = '' ): string {
		unset( $unit_id, $occurrence_id, $window );
		$html = (string) $html;
		if ( '' !== $html ) {
			return $html;
		}
		return self::holds_course( (int) $user_id, (int) $course_id ) ? '' : self::html( (int) $course_id, (int) $user_id );
	}

	public static function holds_course( int $user_id, int $course_id ): bool {
		return $user_id > 0 && array() !== Services::grant_repo()->active_for( $user_id, $course_id ) && null === Services::grant_scope()->for_learner( $user_id, $course_id );
	}

	public static function on_lesson_copied( $old_unit_id = 0, $new_unit_id = 0, $old_session_id = 0, $new_session_id = 0, $actor_id = 0 ): void {
		unset( $old_unit_id, $new_unit_id, $old_session_id, $new_session_id, $actor_id );
	}

	public static function offer( int $course_id ): ?Offer {
		foreach ( Services::offers()->for_target( OfferTarget::COURSE, $course_id ) as $offer ) {
			if ( Services::offers()->on_sale( $offer ) ) {
				return $offer;
			}
		}
		return null;
	}

	public static function html( int $course_id, int $user_id ): string {
		unset( $user_id );
		try {
			$offer = self::offer( $course_id );
			if ( null === $offer ) {
				return '';
			}
			$product = wc_get_product( $offer->variation_id > 0 ? $offer->variation_id : $offer->product_id );
			if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() ) {
				return '';
			}
			if ( 0 === Services::capacity()->remaining( $course_id ) ) {
				return '<div class="rooster-lms-buy" data-course="' . esc_attr( (string) $course_id ) . '"><p class="rooster-lms-unavailable rooster-lms-buy__full">' . esc_html__( 'No places left.', 'rooster-lms' ) . '</p></div>';
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
			return '';
		}
		return '<div class="rooster-lms-buy" data-course="' . esc_attr( (string) $course_id ) . '" data-product="' . esc_attr( (string) $product->get_id() ) . '">'
			. '<p class="rooster-lms-buy__price">' . wp_kses_post( $product->get_price_html() ) . '</p>'
			. '<a class="rooster-lms-button wp-element-button rooster-lms-buy__button" rel="nofollow" href="' . esc_url( self::buy_url( $product ) ) . '">' . esc_html__( 'Buy now', 'rooster-lms' ) . '</a>'
			. '</div>';
	}

	public static function catalogue_prices( $prices, $products = array() ): array {
		$prices   = is_array( $prices ) ? $prices : array();
		$products = is_array( $products ) ? array_filter( array_map( 'intval', $products ) ) : array();
		if ( array() === $products || ! function_exists( 'wc_get_product' ) ) {
			return $prices;
		}
		_prime_post_caches( array_values( array_unique( $products ) ), true, true );
		foreach ( $products as $course_id => $product_id ) {
			$product = wc_get_product( $product_id );
			if ( $product instanceof \WC_Product && $product->is_purchasable() ) {
				$prices[ (int) $course_id ] = (string) $product->get_price_html();
			}
		}
		return $prices;
	}

	public static function buy_url( \WC_Product $product ): string {
		$checkout = wc_get_checkout_url();
		if ( $product instanceof \WC_Product_Variation ) {
			$args = array(
				'add-to-cart'  => $product->get_parent_id(),
				'variation_id' => $product->get_id(),
			);
			foreach ( $product->get_variation_attributes() as $name => $value ) {
				if ( '' === (string) $value ) {
					return (string) $product->get_permalink();
				}
				$args[ (string) $name ] = (string) $value;
			}
			return add_query_arg( array_map( 'rawurlencode', $args ), $checkout );
		}
		return add_query_arg( 'add-to-cart', $product->get_id(), $checkout );
	}
}
