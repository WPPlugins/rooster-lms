<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Consent\ConsentService;
use RoosterLMS\Consent\ConsentSource;
use RoosterLMS\Consent\OffersConsent;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class Checkout {

	public const CONSENT_FIELD = 'rooster_lms_offers_consent';

	public const CONSENT_DEFAULT_FIELD = 'rooster_lms_offers_consent_default';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'woocommerce_check_cart_items', array( self::class, 'check_cart_items' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'add_to_cart_validation' ), 10, 4 );
		add_filter( 'woocommerce_is_sold_individually', array( self::class, 'sold_individually' ), 10, 2 );
		add_filter( 'the_posts', array( self::class, 'expect_products' ), 10, 1 );
		add_filter( 'woocommerce_checkout_registration_required', array( self::class, 'registration_required' ), 20, 1 );
		add_filter( 'woocommerce_checkout_registration_enabled', array( self::class, 'registration_required' ), 20, 1 );
		add_action( 'woocommerce_before_checkout_form', array( self::class, 'account_notice' ), 5 );
		add_action( 'woocommerce_review_order_before_submit', array( self::class, 'consent_box' ), 20 );
		add_action( 'woocommerce_checkout_process', array( self::class, 'verify_checkout' ) );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'store_consent' ), 10, 3 );
	}

	private static function cart_lines(): array {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart instanceof \WC_Cart ) {
			return array();
		}
		$out = array();
		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			$out[]   = array(
				'product_id'   => (int) ( $item['product_id'] ?? 0 ),
				'variation_id' => (int) ( $item['variation_id'] ?? 0 ),
				'qty'          => (int) ( $item['quantity'] ?? 1 ),
				'name'         => $product instanceof \WC_Product ? (string) $product->get_name() : '',
			);
		}
		return $out;
	}

	public static function cart_has_rooster_lines(): bool {
		$lines = self::cart_lines();
		if ( array() === $lines ) {
			return false;
		}
		$by_product = Lines::offers_for_products( array_column( $lines, 'product_id' ) );
		foreach ( $lines as $line ) {
			if ( array() !== Lines::for_line( $by_product, $line['product_id'], $line['variation_id'] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function problems( array $lines, int $user_id ): array {
		if ( array() === $lines ) {
			return array();
		}
		$by_product = Lines::offers_for_products( array_column( $lines, 'product_id' ) );
		$courses    = array();
		$sold       = array();
		$problems   = array();
		foreach ( $lines as $line ) {
			$offers = Lines::for_line( $by_product, $line['product_id'], $line['variation_id'] );
			if ( array() === $offers ) {
				continue;
			}
			$offer = Lines::active( $offers );
			if ( ! $offer instanceof Offer ) {
				$problems[] = self::not_on_sale( $line['name'] );
				continue;
			}
			$sold[] = array( $offer, $line );
			if ( $offer->is_course_based() ) {
				$courses[] = $offer->target_id;
			}
		}
		if ( array() === $sold ) {
			return $problems;
		}
		Services::course_repo()->get_many( $courses );
		$remaining = array() === $courses ? array() : Services::capacity()->remaining_many( $courses );
		$titles    = array();
		foreach ( $sold as $pair ) {
			list( $offer, $line ) = $pair;
			if ( ! Services::offers()->on_sale( $offer ) ) {
				$problems[] = self::not_on_sale( $line['name'] );
				continue;
			}
			if ( OfferTarget::COURSE === $offer->target_type && $line['qty'] > 1 ) {
				/* translators: %s: product name. */
				$problems[] = sprintf( __( 'You can buy one place in %s per order.', 'rooster-lms' ), $line['name'] );
				continue;
			}
			if ( $offer->is_course_based() && 0 === ( $remaining[ $offer->target_id ] ?? null ) && ! self::holds_place( $user_id, $offer->target_id ) ) {
				if ( array() === $titles ) {
					$titles = Services::posts()->titles( ObjectType::COURSE, $courses );
				}
				/* translators: %s: course title. */
				$problems[] = sprintf( __( 'Sorry, %s has no places left.', 'rooster-lms' ), (string) ( $titles[ $offer->target_id ]['title'] ?? $line['name'] ) );
			}
		}
		return $problems;
	}

	private static function not_on_sale( string $name ): string {
		/* translators: %s: product name. */
		return sprintf( __( '%s is not on sale at the moment.', 'rooster-lms' ), '' !== $name ? $name : __( 'This course', 'rooster-lms' ) );
	}

	private static function holds_place( int $user_id, int $course_id ): bool {
		return $user_id > 0 && \RoosterLMS\Blocks\Learner::is_enrolled( $user_id, $course_id );
	}

	public static function check_cart_items(): void {
		try {
			foreach ( self::problems( self::cart_lines(), get_current_user_id() ) as $message ) {
				wc_add_notice( $message, 'error' );
			}
		} catch ( DomainError | DbError $e ) {
			unset( $e );
			wc_add_notice( __( 'The courses in your cart could not be checked. Please try again.', 'rooster-lms' ), 'error' );
		}
	}

	public static function add_to_cart_validation( $passed, $product_id = 0, $qty = 1, $variation_id = 0 ): bool {
		if ( ! $passed ) {
			return false;
		}
		$product  = wc_get_product( (int) $product_id );
		$problems = self::problems(
			array(
				array(
					'product_id'   => (int) $product_id,
					'variation_id' => (int) $variation_id,
					'qty'          => max( 1, (int) $qty ),
					'name'         => $product instanceof \WC_Product ? (string) $product->get_name() : '',
				),
			),
			get_current_user_id()
		);
		foreach ( $problems as $message ) {
			wc_add_notice( $message, 'error' );
		}
		return array() === $problems;
	}

	public static function expect_products( $posts ) {
		if ( ! is_array( $posts ) ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && 'product' === $post->post_type ) {
				$ids[] = (int) $post->ID;
			} elseif ( $post instanceof \WP_Post && 'product_variation' === $post->post_type ) {
				$ids[] = (int) $post->post_parent;
			}
		}
		if ( array() !== $ids ) {
			Lines::expect( $ids );
		}
		return $posts;
	}

	public static function sold_individually( $individually, $product = null ): bool {
		if ( $individually || ! $product instanceof \WC_Product ) {
			return (bool) $individually;
		}
		$product_id = $product->get_parent_id() > 0 ? (int) $product->get_parent_id() : (int) $product->get_id();
		$offers     = Lines::for_line( Lines::offers_for_products( array( $product_id ) ), $product_id, $product->get_parent_id() > 0 ? (int) $product->get_id() : 0 );
		foreach ( $offers as $offer ) {
			if ( OfferTarget::COURSE === $offer->target_type ) {
				return true;
			}
		}
		return false;
	}

	public static function registration_required( $value ): bool {
		return (bool) $value || ( ! is_user_logged_in() && self::cart_has_rooster_lines() );
	}

	public static function account_notice(): void {
		if ( is_user_logged_in() || ! self::cart_has_rooster_lines() ) {
			return;
		}
		wc_print_notice( __( 'Courses are linked to your account: log in, or create an account with this order, to buy them.', 'rooster-lms' ), 'notice' );
	}

	public static function consent_default( int $user_id ): bool {
		$offers = $user_id > 0 ? Services::consent()->of( $user_id )['offers'] : OffersConsent::NOT_ASKED;
		return OffersConsent::YES === $offers || ( in_array( $offers, array( OffersConsent::NOT_ASKED, OffersConsent::SOFT ), true ) && ConsentService::soft_optin() );
	}

	public static function consent_box(): void {
		if ( ! self::cart_has_rooster_lines() ) {
			return;
		}
		echo wp_kses( self::consent_html( self::consent_default( get_current_user_id() ) ), Kses::front() );
	}

	public static function consent_html( bool $checked ): string {
		return '<p class="form-row rooster-lms-offers-consent">'
			. '<input type="hidden" name="' . esc_attr( self::CONSENT_DEFAULT_FIELD ) . '" value="' . ( $checked ? '1' : '0' ) . '" />'
			. '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">'
			. '<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="' . esc_attr( self::CONSENT_FIELD ) . '" value="1"' . checked( $checked, true, false ) . ' /> '
			. '<span>' . esc_html__( 'Tell me about related lessons', 'rooster-lms' ) . '</span>'
			. '</label>'
			. '<span class="description">' . esc_html__( 'Occasional e-mails about new lessons related to the ones you buy. You can stop them at any time.', 'rooster-lms' ) . '</span>'
			. '</p>';
	}

	public static function verify_checkout(): void {
		self::$checkout_verified = AdminRequest::posted_nonce_valid( 'woocommerce-process-checkout-nonce', 'woocommerce-process_checkout' );
	}

	private static bool $checkout_verified = false;

	public static function store_consent( $order_id, $posted = array(), $order = null ): void {
		unset( $posted );
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! self::$checkout_verified || ! AdminRequest::posted_has( self::CONSENT_DEFAULT_FIELD ) ) {
			return;
		}
		$ticked  = '1' === AdminRequest::posted_key( self::CONSENT_FIELD );
		$started = '1' === AdminRequest::posted_key( self::CONSENT_DEFAULT_FIELD );
		self::apply_consent( $order, $ticked, $started );
	}

	public static function apply_consent( \WC_Order $order, bool $ticked, bool $started ): bool {
		$user = (int) $order->get_customer_id();
		if ( $user <= 0 || ( ! $ticked && ! $started ) || ! Lines::has_rooster_lines( $order ) ) {
			return false;
		}
		try {
			Services::people()->sync( $user );
			if ( $ticked && $started ) {
				return Services::consent()->set_soft_optin( $user, ConsentSource::CHECKOUT, Actor::system() );
			}
			return Services::consent()->set_offers( $user, $ticked, ConsentSource::CHECKOUT, Actor::system() );
		} catch ( DomainError | DbError $e ) {
			unset( $e );
			return false;
		}
	}
}
