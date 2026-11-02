<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;

defined( 'ABSPATH' ) || exit;

final class Tables {

	public const EVENTS          = 'amelia_events';
	public const PERIODS         = 'amelia_events_periods';
	public const TAGS            = 'amelia_events_tags';
	public const TICKETS         = 'amelia_events_to_tickets';
	public const USERS           = 'amelia_users';
	public const BOOKINGS        = 'amelia_customer_bookings';
	public const BOOKING_PERIODS = 'amelia_customer_bookings_to_events_periods';
	public const PAYMENTS        = 'amelia_payments';
	public const LOCATIONS       = 'amelia_locations';

	public const PLUGIN_FILE = 'ameliabooking/ameliabooking.php';

	public const ITEM_META = 'ameliabooking';

	public const REQUIRED = array( self::EVENTS, self::PERIODS, self::USERS, self::BOOKINGS, self::BOOKING_PERIODS );

	public const PAID_ORDER_STATUSES = array( 'wc-completed', 'wc-processing', 'wc-on-hold' );

	private static array $present = array();

	public static function table( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . $short;
	}

	public static function exists( string $short ): bool {
		if ( isset( self::$present[ $short ] ) ) {
			return self::$present[ $short ];
		}
		try {
			Db::value( 'SELECT 1 FROM %i LIMIT 1', self::table( $short ) );
			self::$present[ $short ] = true;
		} catch ( DbError $e ) {
			if ( 1146 !== $e->errno ) {
				throw $e;
			}
			self::$present[ $short ] = false;
		}
		return self::$present[ $short ];
	}

	public static function forget(): void {
		self::$present = array();
	}

	public static function ready(): bool {
		foreach ( self::REQUIRED as $short ) {
			if ( ! self::exists( $short ) ) {
				return false;
			}
		}
		return true;
	}

	public static function count( string $short ): int {
		return self::exists( $short ) ? (int) Db::value( 'SELECT COUNT(*) FROM %i', self::table( $short ) ) : 0;
	}

	public static function version(): string {
		return \RoosterLMS\Core\PluginFiles::version( self::PLUGIN_FILE );
	}

	public static function events(): array {
		if ( ! self::exists( self::EVENTS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, name, status, price, maxCapacity, locationId, customLocation, zoomUserId, created, settings, customPricing, pictureFullPath FROM %i ORDER BY id', self::table( self::EVENTS ) ) as $row ) {
			$settings                = json_decode( (string) ( $row['settings'] ?? '' ), true );
			$product                 = is_array( $settings ) && is_array( $settings['payments']['wc'] ?? null ) ? (int) ( $settings['payments']['wc']['productId'] ?? 0 ) : 0;
			$out[ (int) $row['id'] ] = array(
				'id'              => (int) $row['id'],
				'name'            => (string) $row['name'],
				'status'          => (string) $row['status'],
				'price'           => (float) $row['price'],
				'capacity'        => max( 0, (int) $row['maxCapacity'] ),
				'location_id'     => (int) ( $row['locationId'] ?? 0 ),
				'custom_location' => trim( (string) ( $row['customLocation'] ?? '' ) ),
				'zoom_user'       => (string) ( $row['zoomUserId'] ?? '' ),
				'created'         => (string) $row['created'],
				'product'         => max( 0, $product ),
				'custom_pricing'  => (int) ( $row['customPricing'] ?? 0 ) > 0,
				'picture'         => (string) ( $row['pictureFullPath'] ?? '' ),
			);
		}
		return $out;
	}

	public static function periods(): array {
		if ( ! self::exists( self::PERIODS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, eventId, periodStart, periodEnd, zoomMeeting FROM %i ORDER BY periodStart, id', self::table( self::PERIODS ) ) as $row ) {
			$zoom                    = json_decode( (string) ( $row['zoomMeeting'] ?? '' ), true );
			$id                      = is_array( $zoom ) && is_scalar( $zoom['id'] ?? null ) ? preg_replace( '/[^0-9]/', '', (string) $zoom['id'] ) : '';
			$out[ (int) $row['id'] ] = array(
				'id'       => (int) $row['id'],
				'event'    => (int) $row['eventId'],
				'start'    => (string) $row['periodStart'],
				'end'      => (string) $row['periodEnd'],
				'zoom_id'  => (string) $id,
				'join_url' => is_array( $zoom ) && is_string( $zoom['joinUrl'] ?? null ) ? trim( $zoom['joinUrl'] ) : '',
			);
		}
		return $out;
	}

	public static function tags(): array {
		if ( ! self::exists( self::TAGS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT eventId, name FROM %i WHERE eventId IS NOT NULL ORDER BY id', self::table( self::TAGS ) ) as $row ) {
			$name = trim( (string) $row['name'] );
			if ( '' !== $name ) {
				$out[ (int) $row['eventId'] ][] = $name;
			}
		}
		return $out;
	}

	public static function orphan_tags(): int {
		return self::exists( self::TAGS ) ? (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE eventId IS NULL', self::table( self::TAGS ) ) : 0;
	}

	public static function tickets(): array {
		if ( ! self::exists( self::TICKETS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, eventId, enabled, price, dateRanges, spots FROM %i ORDER BY id', self::table( self::TICKETS ) ) as $row ) {
			$ranges = json_decode( (string) ( $row['dateRanges'] ?? '' ), true );
			$list   = array();
			foreach ( is_array( $ranges ) ? $ranges : array() as $range ) {
				if ( is_array( $range ) && ! empty( $range['enabled'] ) ) {
					$list[] = array(
						'start' => (string) ( $range['startDate'] ?? '' ),
						'end'   => (string) ( $range['endDate'] ?? '' ),
						'price' => (float) ( $range['price'] ?? 0 ),
					);
				}
			}
			$out[ (int) $row['eventId'] ][] = array(
				'id'          => (int) $row['id'],
				'enabled'     => (int) $row['enabled'] > 0,
				'price'       => (float) $row['price'],
				'spots'       => (int) $row['spots'],
				'date_ranges' => $list,
			);
		}
		return $out;
	}

	public static function locations( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids || ! self::exists( self::LOCATIONS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, name, address FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table( self::LOCATIONS ) ), $ids ) ) as $row ) {
			$out[ (int) $row['id'] ] = array(
				'name'    => trim( (string) $row['name'] ),
				'address' => trim( (string) ( $row['address'] ?? '' ) ),
			);
		}
		return $out;
	}

	public static function customers(): array {
		if ( ! self::exists( self::USERS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( "SELECT id, externalId, email, firstName, lastName FROM %i WHERE type = 'customer' ORDER BY id", self::table( self::USERS ) ) as $row ) {
			$out[ (int) $row['id'] ] = array(
				'id'         => (int) $row['id'],
				'wp_user'    => (int) ( $row['externalId'] ?? 0 ),
				'email'      => strtolower( trim( (string) ( $row['email'] ?? '' ) ) ),
				'first_name' => trim( (string) $row['firstName'] ),
				'last_name'  => trim( (string) $row['lastName'] ),
			);
		}
		return $out;
	}

	public static function bookings(): array {
		if ( ! self::exists( self::BOOKINGS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, customerId, status, price, persons, created, info FROM %i WHERE appointmentId IS NULL ORDER BY id', self::table( self::BOOKINGS ) ) as $row ) {
			$info                    = json_decode( (string) ( $row['info'] ?? '' ), true );
			$out[ (int) $row['id'] ] = array(
				'id'       => (int) $row['id'],
				'customer' => (int) $row['customerId'],
				'status'   => (string) ( $row['status'] ?? '' ),
				'price'    => (float) $row['price'],
				'persons'  => (int) $row['persons'],
				'created'  => (string) ( $row['created'] ?? '' ),
				'locale'   => is_array( $info ) && is_string( $info['locale'] ?? null ) ? substr( $info['locale'], 0, 12 ) : '',
			);
		}
		return $out;
	}

	public static function booking_periods(): array {
		if ( ! self::exists( self::BOOKING_PERIODS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT customerBookingId, eventPeriodId FROM %i ORDER BY customerBookingId, eventPeriodId', self::table( self::BOOKING_PERIODS ) ) as $row ) {
			$out[ (int) $row['customerBookingId'] ][] = (int) $row['eventPeriodId'];
		}
		return $out;
	}

	public static function payments(): array {
		if ( ! self::exists( self::PAYMENTS ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( "SELECT id, customerBookingId, amount, status, gateway, dateTime, wcOrderId, wcOrderItemId FROM %i WHERE customerBookingId IS NOT NULL AND (entity = 'event' OR entity IS NULL) ORDER BY id", self::table( self::PAYMENTS ) ) as $row ) {
			$booking = (int) $row['customerBookingId'];
			if ( isset( $out[ $booking ] ) ) {
				continue;
			}
			$out[ $booking ] = array(
				'id'            => (int) $row['id'],
				'amount'        => (float) $row['amount'],
				'status'        => (string) $row['status'],
				'gateway'       => (string) $row['gateway'],
				'paid_at'       => (string) ( $row['dateTime'] ?? '' ),
				'order_id'      => (int) ( $row['wcOrderId'] ?? 0 ),
				'order_item_id' => (int) ( $row['wcOrderItemId'] ?? 0 ),
			);
		}
		return $out;
	}

	public static function orders( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		if ( self::exists( 'wc_orders' ) ) {
			foreach ( Db::rows( 'SELECT id, status, customer_id, billing_email FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table( 'wc_orders' ) ), $ids ) ) as $row ) {
				$out[ (int) $row['id'] ] = array(
					'status'        => (string) $row['status'],
					'customer_id'   => (int) ( $row['customer_id'] ?? 0 ),
					'billing_email' => strtolower( trim( (string) ( $row['billing_email'] ?? '' ) ) ),
				);
			}
		}
		$missing = array_values( array_diff( $ids, array_keys( $out ) ) );
		if ( array() !== $missing ) {
			foreach ( Db::rows( "SELECT ID, post_status FROM %i WHERE post_type = 'shop_order' AND ID IN (" . implode( ',', array_fill( 0, count( $missing ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $missing ) ) as $row ) {
				$id         = (int) $row['ID'];
				$out[ $id ] = array(
					'status'        => (string) $row['post_status'],
					'customer_id'   => (int) Db::value( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s LIMIT 1', $wpdb->postmeta, $id, '_customer_user' ),
					'billing_email' => strtolower( trim( (string) Db::value( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s LIMIT 1', $wpdb->postmeta, $id, '_billing_email' ) ) ),
				);
			}
		}
		return $out;
	}

	public static function order_items( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids || ! self::exists( 'woocommerce_order_items' ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT order_item_id, order_id FROM %i WHERE order_item_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table( 'woocommerce_order_items' ) ), $ids ) ) as $row ) {
			$out[ (int) $row['order_item_id'] ] = (int) $row['order_id'];
		}
		return $out;
	}

	public static function booking_items(): array {
		if ( ! self::exists( 'woocommerce_order_itemmeta' ) ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT order_item_id, meta_value FROM %i WHERE meta_key = %s ORDER BY order_item_id', self::table( 'woocommerce_order_itemmeta' ), self::ITEM_META ) as $row ) {
			$event                              = preg_match( '/s:7:"eventId";i:(\d+);/', (string) $row['meta_value'], $m ) ? (int) $m[1] : 0;
			$out[ (int) $row['order_item_id'] ] = $event;
		}
		return $out;
	}
}
