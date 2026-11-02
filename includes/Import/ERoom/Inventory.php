<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\Amelia\Tables;
use RoosterLMS\Live\ERoom\ERoom;

defined( 'ABSPATH' ) || exit;

final class Inventory {

	public const TYPES = array( ERoom::MEETING, ERoom::WEBINAR, ERoom::MS_MEETING );

	public const STATUSES = array( 'publish', 'future', 'private' );

	public const PRODUCT_MEETING = '_meeting_id';
	public const PRODUCT_BUYERS  = 'stm_customer';
	public const PRODUCT_GUESTS  = 'stm_customer_guest_customers_email';

	private static ?array $products = null;

	public static function meetings(): array {
		global $wpdb;
		return array_map(
			'intval',
			Db::col(

					'SELECT ID FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( self::TYPES ), '%s' ) ) . ') AND post_status IN (' . implode( ',', array_fill( 0, count( self::STATUSES ), '%s' ) ) . ') ORDER BY ID',
					array_merge( array( $wpdb->posts ), self::TYPES, self::STATUSES )

			)
		);
	}

	public static function census(): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT post_type, post_status, COUNT(*) AS n FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( self::TYPES ), '%s' ) ) . ") AND post_status <> 'auto-draft' GROUP BY post_type, post_status ORDER BY post_type, post_status", array_merge( array( $wpdb->posts ), self::TYPES ) ) as $row ) {
			$out[ (string) $row['post_type'] . ':' . (string) $row['post_status'] ] = (int) $row['n'];
		}
		return $out;
	}

	public static function products(): array {
		if ( null !== self::$products ) {
			return self::$products;
		}
		global $wpdb;
		$out  = array();
		$rows = Db::rows( "SELECT p.ID, m.meta_value FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft') ORDER BY p.ID", $wpdb->posts, $wpdb->postmeta, self::PRODUCT_MEETING );
		foreach ( $rows as $row ) {
			$meeting = (int) $row['meta_value'];
			if ( $meeting <= 0 ) {
				continue;
			}
			$product         = (int) $row['ID'];
			$out[ $product ] = array(
				'product' => $product,
				'meeting' => $meeting,
				'buyers'  => self::users( self::meta_list( $product, self::PRODUCT_BUYERS ) ),
				'guests'  => count( self::meta_list( $product, self::PRODUCT_GUESTS ) ),
			);
		}
		self::$products = $out;
		return $out;
	}

	public static function purchasable(): array {
		$out = array();
		foreach ( self::products() as $p ) {
			$out[ $p['meeting'] ] = true;
		}
		return $out;
	}

	public static function order_lines( int $product, int $user_id ): array {
		return self::lines( $product, $user_id, true );
	}

	public static function has_order_lines( int $product, int $user_id ): bool {
		return array() !== self::lines( $product, $user_id, false );
	}

	private static function lines( int $product, int $user_id, bool $paid ): array {
		if ( ! Tables::exists( 'woocommerce_order_items' ) || ! Tables::exists( 'woocommerce_order_itemmeta' ) ) {
			return array();
		}
		$rows = Db::rows( "SELECT i.order_item_id, i.order_id FROM %i i JOIN %i m ON m.order_item_id = i.order_item_id AND m.meta_key = '_product_id' WHERE i.order_item_type = 'line_item' AND m.meta_value = %s ORDER BY i.order_item_id", Tables::table( 'woocommerce_order_items' ), Tables::table( 'woocommerce_order_itemmeta' ), (string) $product );
		if ( array() === $rows ) {
			return array();
		}
		$orders = Tables::orders( array_map( static fn( array $r ): int => (int) $r['order_id'], $rows ) );
		$out    = array();
		foreach ( $rows as $row ) {
			$order = $orders[ (int) $row['order_id'] ] ?? null;
			if ( null !== $order && $user_id === $order['customer_id'] && ( ! $paid || in_array( $order['status'], array( 'wc-completed', 'wc-processing', 'completed', 'processing' ), true ) ) ) {
				$out[] = array(
					'item'  => (int) $row['order_item_id'],
					'order' => (int) $row['order_id'],
				);
			}
		}
		return $out;
	}

	public static function forget(): void {
		self::$products = null;
		Tables::forget();
	}

	private static function meta_list( int $post_id, string $key ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::col( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s ORDER BY meta_id', $wpdb->postmeta, $post_id, $key ) as $raw ) {
			$value = maybe_unserialize( (string) $raw );
			if ( is_string( $value ) ) {
				$json  = json_decode( $value, true );
				$value = is_array( $json ) ? $json : explode( ',', $value );
			}
			foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
				$item = is_scalar( $item ) ? trim( (string) $item ) : '';
				if ( '' !== $item ) {
					$out[] = $item;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function users( array $values ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $values ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$found = array_map( 'intval', Db::col( 'SELECT ID FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY ID', array_merge( array( $wpdb->users ), $ids ) ) );
		return $found;
	}
}
