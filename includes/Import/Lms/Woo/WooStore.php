<?php

namespace RoosterLMS\Import\Lms\Woo;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;

defined( 'ABSPATH' ) || exit;

final class WooStore {

	public const PAID = array( 'wc-completed', 'wc-processing' );

	public const SUBSCRIPTION_TYPES = array( 'subscription', 'variable-subscription' );

	public static function available(): bool {
		return RawReader::has_table( 'woocommerce_order_items' ) && RawReader::has_table( 'woocommerce_order_itemmeta' );
	}

	public static function hpos(): bool {
		return 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ) && RawReader::has_table( 'wc_orders' );
	}

	public static function lines( array $products, int $after, int $limit ): array {
		$products = RawReader::ids( $products );
		if ( array() === $products || ! self::available() ) {
			return array();
		}
		global $wpdb;
		return self::fetch( SqlPart::of( ' AND pm.meta_value IN (' . implode( ',', array_fill( 0, count( $products ), '%s' ) ) . ')', array_map( 'strval', $products ) ), $after, $limit );
	}

	public static function lines_of_orders( array $orders, int $after, int $limit ): array {
		$orders = RawReader::ids( $orders );
		if ( array() === $orders || ! self::available() ) {
			return array();
		}
		global $wpdb;
		return self::fetch( SqlPart::of( ' AND i.order_id IN (' . implode( ',', array_fill( 0, count( $orders ), '%d' ) ) . ')', $orders ), $after, $limit );
	}

	private static function fetch( SqlPart $where, int $after, int $limit ): array {
		global $wpdb;
		$items    = $wpdb->prefix . 'woocommerce_order_items';
		$itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( self::hpos() ) {
			$sql = SqlPart::of(
				"SELECT i.order_item_id, i.order_id, pm.meta_value AS product, vm.meta_value AS variation, qm.meta_value AS qty, tm.meta_value AS total, o.customer_id AS user_id, o.date_created_gmt AS created, o.currency FROM %i i JOIN %i pm ON pm.order_item_id = i.order_item_id AND pm.meta_key = '_product_id' LEFT JOIN %i vm ON vm.order_item_id = i.order_item_id AND vm.meta_key = '_variation_id' LEFT JOIN %i qm ON qm.order_item_id = i.order_item_id AND qm.meta_key = '_qty' LEFT JOIN %i tm ON tm.order_item_id = i.order_item_id AND tm.meta_key = '_line_total' JOIN %i o ON o.id = i.order_id AND o.type = 'shop_order' AND o.status IN (%s, %s) WHERE i.order_item_type = 'line_item' AND i.order_item_id > %d",
				$items,
				$itemmeta,
				$itemmeta,
				$itemmeta,
				$itemmeta,
				$wpdb->prefix . 'wc_orders',
				self::PAID[0],
				self::PAID[1],
				$after
			);
		} else {
			$sql = SqlPart::of(
				"SELECT i.order_item_id, i.order_id, pm.meta_value AS product, vm.meta_value AS variation, qm.meta_value AS qty, tm.meta_value AS total, cu.meta_value AS user_id, p.post_date_gmt AS created, cr.meta_value AS currency FROM %i i JOIN %i pm ON pm.order_item_id = i.order_item_id AND pm.meta_key = '_product_id' LEFT JOIN %i vm ON vm.order_item_id = i.order_item_id AND vm.meta_key = '_variation_id' LEFT JOIN %i qm ON qm.order_item_id = i.order_item_id AND qm.meta_key = '_qty' LEFT JOIN %i tm ON tm.order_item_id = i.order_item_id AND tm.meta_key = '_line_total' JOIN %i p ON p.ID = i.order_id AND p.post_type = 'shop_order' AND p.post_status IN (%s, %s) LEFT JOIN %i cu ON cu.post_id = p.ID AND cu.meta_key = '_customer_user' LEFT JOIN %i cr ON cr.post_id = p.ID AND cr.meta_key = '_order_currency' WHERE i.order_item_type = 'line_item' AND i.order_item_id > %d",
				$items,
				$itemmeta,
				$itemmeta,
				$itemmeta,
				$itemmeta,
				$wpdb->posts,
				self::PAID[0],
				self::PAID[1],
				$wpdb->postmeta,
				$wpdb->postmeta,
				$after
			);
		}
		$out = array();
		foreach ( Db::rows( $sql->add( $where )->add( SqlPart::of( ' ORDER BY i.order_item_id LIMIT %d', max( 1, $limit ) ) ) ) as $row ) {
			$out[] = array(
				'item'      => (int) $row['order_item_id'],
				'order'     => (int) $row['order_id'],
				'product'   => RawReader::int( $row['product'] ),
				'variation' => RawReader::int( $row['variation'] ?? 0 ),
				'qty'       => max( 1, RawReader::int( $row['qty'] ?? 1 ) ),
				'total'     => is_numeric( $row['total'] ?? null ) ? (string) $row['total'] : null,
				'user'      => RawReader::int( $row['user_id'] ?? 0 ),
				'date'      => TimeRules::from_utc( (string) ( $row['created'] ?? '' ) ),
				'currency'  => strtoupper( RawReader::str( $row['currency'] ?? '' ) ),
			);
		}
		return $out;
	}

	public static function refunded( array $lines ): array {
		$ids = array_values( array_unique( array_map( static fn( array $l ): int => (int) $l['item'], $lines ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$back     = array();
		foreach ( Db::rows( "SELECT r.meta_value AS item, SUM(ABS(CAST(q.meta_value AS DECIMAL(18,4)))) AS qty, SUM(ABS(CAST(t.meta_value AS DECIMAL(18,4)))) AS amount FROM %i r LEFT JOIN %i q ON q.order_item_id = r.order_item_id AND q.meta_key = '_qty' LEFT JOIN %i t ON t.order_item_id = r.order_item_id AND t.meta_key = '_line_total' WHERE r.meta_key = '_refunded_item_id' AND r.meta_value IN (" . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') GROUP BY r.meta_value', array_merge( array( $itemmeta, $itemmeta, $itemmeta ), array_map( 'strval', $ids ) ) ) as $row ) {
			$back[ RawReader::int( $row['item'] ) ] = array( (float) $row['qty'], (float) $row['amount'] );
		}
		$out = array();
		foreach ( $lines as $l ) {
			$b = $back[ (int) $l['item'] ] ?? null;
			if ( null === $b ) {
				continue;
			}
			$total = null === $l['total'] ? 0.0 : (float) $l['total'];
			if ( $b[0] >= (float) $l['qty'] || ( $total > 0 && $b[1] + 0.001 >= $total ) ) {
				$out[ (int) $l['item'] ] = true;
			}
		}
		return $out;
	}

	public static function products( array $ids ): array {
		$ids = RawReader::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $ids, RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::col( "SELECT ID FROM %i WHERE post_type = 'product' AND post_status NOT IN ('trash', 'auto-draft') AND ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $id ) {
				$out[ (int) $id ] = true;
			}
		}
		return $out;
	}

	public static function subscription_products( array $ids ): array {
		$ids = RawReader::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$rows = Db::col( "SELECT tr.object_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type' JOIN %i t ON t.term_id = tt.term_id WHERE t.slug IN (" . implode( ',', array_fill( 0, count( self::SUBSCRIPTION_TYPES ), '%s' ) ) . ') AND tr.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ), self::SUBSCRIPTION_TYPES, $ids ) );
		return array_fill_keys( array_map( 'intval', $rows ), true );
	}

	public static function titles( array $ids ): array {
		$ids = RawReader::ids( $ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT ID, post_title FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$out[ (int) $row['ID'] ] = (string) $row['post_title'];
		}
		return $out;
	}

	public static function orders( array $orders ): array {
		$orders = RawReader::ids( $orders );
		if ( array() === $orders ) {
			return array();
		}
		global $wpdb;
		$hpos = self::hpos();
		$sql  = $hpos
			? SqlPart::of( "SELECT id FROM %i WHERE type = 'shop_order' AND id IN (" . implode( ',', array_fill( 0, count( $orders ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'wc_orders' ), $orders ) )
			: SqlPart::of( "SELECT ID FROM %i WHERE post_type = 'shop_order' AND ID IN (" . implode( ',', array_fill( 0, count( $orders ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $orders ) );
		return array_fill_keys( array_map( 'intval', Db::col( $sql ) ), true );
	}
}
