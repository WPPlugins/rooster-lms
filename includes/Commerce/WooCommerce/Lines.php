<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\OfferState;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Lines {

	private static array $memo = array();

	private static array $expected = array();

	public static function expect( array $product_ids ): void {
		foreach ( CourseRepository::ids( $product_ids ) as $id ) {
			if ( ! isset( self::$memo[ $id ] ) ) {
				self::$expected[ $id ] = true;
			}
		}
	}

	public static function offers_for_products( array $product_ids ): array {
		$product_ids = CourseRepository::ids( $product_ids );
		$missing     = array_values( array_diff( $product_ids, array_keys( self::$memo ) ) );
		if ( array() !== $missing ) {
			$missing        = array_values( array_unique( array_merge( $missing, array_keys( array_diff_key( self::$expected, self::$memo ) ) ) ) );
			self::$expected = array();
			foreach ( $missing as $id ) {
				self::$memo[ $id ] = array();
			}
			foreach ( Services::offers()->for_products( $missing, true ) as $id => $offers ) {
				self::$memo[ (int) $id ] = $offers;
			}
		}
		$out = array();
		foreach ( $product_ids as $id ) {
			$out[ $id ] = self::$memo[ $id ] ?? array();
		}
		return $out;
	}

	public static function for_line( array $by_product, int $product_id, int $variation_id ): array {
		$own  = array();
		$base = array();
		foreach ( $by_product[ $product_id ] ?? array() as $offer ) {
			if ( $variation_id > 0 && $offer->variation_id === $variation_id ) {
				$own[] = $offer;
			} elseif ( 0 === $offer->variation_id ) {
				$base[] = $offer;
			}
		}
		return array_merge( $own, $base );
	}

	public static function active( array $offers ): ?Offer {
		foreach ( $offers as $offer ) {
			if ( OfferState::ACTIVE === $offer->state ) {
				return $offer;
			}
		}
		return null;
	}

	public static function order_lines( \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( $item instanceof \WC_Order_Item_Product && (int) $item->get_product_id() > 0 ) {
				$items[ (int) $item_id ] = $item;
			}
		}
		if ( array() === $items ) {
			return array();
		}
		$by_product = self::offers_for_products( array_map( static fn( \WC_Order_Item_Product $i ): int => (int) $i->get_product_id(), $items ) );
		$out        = array();
		foreach ( $items as $item_id => $item ) {
			$offers = self::for_line( $by_product, (int) $item->get_product_id(), (int) $item->get_variation_id() );
			if ( array() === $offers ) {
				continue;
			}
			$out[ $item_id ] = array(
				'item'         => $item,
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'qty'          => max( 1, (int) $item->get_quantity() ),
				'offers'       => $offers,
				'offer'        => self::active( $offers ),
			);
		}
		return $out;
	}

	public static function has_rooster_lines( \WC_Order $order ): bool {
		return array() !== self::order_lines( $order );
	}

	public static function forget(): void {
		self::$memo     = array();
		self::$expected = array();
	}
}
