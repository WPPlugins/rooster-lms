<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Commerce\OfferTarget;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class StockMirror {

	private static array $dirty = array();

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_sale_changed', array( self::class, 'on_sale_changed' ), 10, 3 );
		add_action( 'rooster_lms_grant_changed', array( self::class, 'on_grant_changed' ), 10, 4 );
		add_action( 'rooster_lms_enrolment_ended', array( self::class, 'on_enrolment_ended' ), 10, 3 );
		add_action( 'rooster_lms_course_capacity_changed', array( self::class, 'sync_course' ), 10, 1 );
		add_action( 'woocommerce_reduce_order_stock', array( self::class, 'on_order_stock' ), 20, 1 );
		add_action( 'woocommerce_restore_order_stock', array( self::class, 'on_order_stock' ), 20, 1 );
		add_action( 'shutdown', array( self::class, 'flush' ), 5 );
	}

	public static function on_sale_changed( $sale_id, $state = '', $flags = 0 ): void {
		unset( $state, $flags );
		$sale  = Services::sales()->get( (int) $sale_id );
		$offer = null === $sale ? null : Services::offers()->get( $sale->offer_id );
		if ( null !== $offer && $offer->is_course_based() ) {
			unset( self::$dirty[ $offer->target_id ] );
			self::sync_course( $offer->target_id );
		}
	}

	public static function on_order_stock( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( 'woocommerce_reduce_order_stock' === current_action() && ! Granting::is_paid( $order ) ) {
			return;
		}
		$courses = array();
		foreach ( Lines::order_lines( $order ) as $line ) {
			$offer = $line['offer'] ?? null;
			if ( null !== $offer && $offer->is_course_based() ) {
				$courses[ $offer->target_id ] = true;
			}
		}
		foreach ( array_keys( $courses ) as $course_id ) {
			unset( self::$dirty[ $course_id ] );
			self::sync_course( $course_id );
		}
	}

	public static function on_grant_changed( $grant_id, $org_id = 0, $user_id = 0, $course_id = 0 ): void {
		unset( $grant_id, $org_id, $user_id );
		if ( (int) $course_id > 0 ) {
			self::$dirty[ (int) $course_id ] = true;
		}
	}

	public static function on_enrolment_ended( $enrolment_id, $user_id = 0, $course_id = 0 ): void {
		unset( $enrolment_id, $user_id );
		if ( (int) $course_id > 0 ) {
			self::$dirty[ (int) $course_id ] = true;
		}
	}

	public static function flush(): int {
		$n = 0;
		foreach ( array_keys( self::$dirty ) as $course_id ) {
			unset( self::$dirty[ $course_id ] );
			$n += self::sync_course( $course_id );
		}
		return $n;
	}

	public static function sync_course( $course_id ): int {
		$course_id = (int) $course_id;
		if ( $course_id <= 0 || ! Compat::active() ) {
			return 0;
		}
		try {
			$offers = Services::offers()->for_target( OfferTarget::COURSE, $course_id );
			if ( array() === $offers ) {
				return 0;
			}
			Services::course_repo()->forget( array( $course_id ) );
			$remaining = Services::capacity()->remaining( $course_id );
		} catch ( DomainError | DbError $e ) {
			unset( $e );
			return 0;
		}
		$n    = 0;
		$seen = array();
		foreach ( $offers as $offer ) {
			$id = $offer->variation_id > 0 ? $offer->variation_id : $offer->product_id;
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$product     = wc_get_product( $id );
			if ( $product instanceof \WC_Product && self::apply( $product, $remaining ) ) {
				++$n;
			}
		}
		return $n;
	}

	public static function apply( \WC_Product $product, ?int $remaining ): bool {
		if ( null === $remaining ) {
			if ( ! $product->get_manage_stock( 'edit' ) ) {
				return false;
			}
			$product->set_manage_stock( false );
			$product->set_stock_status( 'instock' );
			$product->save();
			return true;
		}
		if ( true === $product->get_manage_stock( 'edit' ) && (int) $product->get_stock_quantity( 'edit' ) === $remaining && 'no' === $product->get_backorders( 'edit' ) ) {
			return false;
		}
		$product->set_manage_stock( true );
		$product->set_backorders( 'no' );
		$product->set_stock_quantity( $remaining );
		$product->save();
		return true;
	}

	public static function forget(): void {
		self::$dirty = array();
	}
}
