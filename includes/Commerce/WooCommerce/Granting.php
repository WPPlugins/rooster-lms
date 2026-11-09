<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Commerce\Offer;
use RoosterLMS\Commerce\Sale;
use RoosterLMS\Commerce\SaleLine;
use RoosterLMS\Commerce\SaleState;
use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Granting {

	public const CANCEL_STATUSES = array( 'cancelled', 'failed' );

	private static bool $registered = false;

	private static array $noted = array();

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		foreach ( self::paid_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( self::class, 'on_paid_status' ), 5, 2 );
		}
		add_action( 'woocommerce_payment_complete', array( self::class, 'on_paid_status' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refunded' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'on_deleted' ), 10, 1 );
		add_action( 'before_delete_post', array( self::class, 'on_deleted_post' ), 10, 2 );
		( new GuestClaim() )->register();
	}

	public static function paid_statuses(): array {
		$statuses = function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		return array_values( array_unique( array_map( static fn( $s ): string => str_replace( 'wc-', '', (string) $s ), $statuses ) ) );
	}

	public static function is_paid( \WC_Order $order ): bool {
		return in_array( (string) $order->get_status(), self::paid_statuses(), true );
	}

	public static function on_paid_status( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order && ! $order instanceof \WC_Order_Refund && self::is_paid( $order ) ) {
			self::grant_order( $order );
		}
	}

	public static function on_status_changed( $order_id, $from = '', $to = '', $order = null ): void {
		unset( $from );
		$to = (string) $to;
		if ( 'refunded' !== $to && ! in_array( $to, self::CANCEL_STATUSES, true ) ) {
			return;
		}
		$order_id = (int) $order_id;
		$ended    = 0;
		foreach ( Services::sales()->for_order( $order_id ) as $sale ) {
			if ( ! $sale->is_granted() ) {
				continue;
			}
			$done   = self::attempt(
				static fn() => 'refunded' === $to
					? Services::sales()->record_refund( $sale->order_item_id, true, Actor::system() )
					: Services::sales()->record_cancelled( $sale->order_item_id, Actor::system() )
			);
			$ended += $done instanceof Sale && ! $done->is_granted() ? 1 : 0;
		}
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $ended > 0 && $order instanceof \WC_Order ) {
			$order->add_order_note(
				'refunded' === $to
					? __( 'Rooster LMS: access ended (the order was refunded).', 'rooster-lms' )
					: __( 'Rooster LMS: access ended (the order was cancelled after payment).', 'rooster-lms' )
			);
		}
	}

	public static function on_refunded( $order_id, $refund_id = 0 ): void {
		unset( $refund_id );
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$ended = array();
		foreach ( Services::sales()->for_order( (int) $order->get_id() ) as $sale ) {
			if ( ! $sale->is_granted() || ! self::line_fully_refunded( $order, $sale->order_item_id ) ) {
				continue;
			}
			$done = self::attempt( static fn() => Services::sales()->record_refund( $sale->order_item_id, true, Actor::system() ) );
			if ( $done instanceof Sale && SaleState::REFUNDED === $done->state ) {
				$ended[] = self::line_name( $order, $sale->order_item_id );
			}
		}
		if ( array() !== $ended ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: product names. */
					__( 'Rooster LMS: access ended for %s (refunded in full).', 'rooster-lms' ),
					implode( ', ', $ended )
				)
			);
		}
	}

	public static function line_fully_refunded( \WC_Order $order, int $item_id ): bool {
		$item = $order->get_item( $item_id );
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return 'refunded' === $order->get_status();
		}
		$qty = max( 1, (int) $item->get_quantity() );
		if ( abs( (int) $order->get_qty_refunded_for_item( $item_id ) ) >= $qty ) {
			return true;
		}
		$total = (float) $item->get_total();
		$back  = abs( (float) $order->get_total_refunded_for_item( $item_id ) );
		if ( $total > 0 && $back + 0.001 >= $total ) {
			return true;
		}
		return 'refunded' === $order->get_status();
	}

	public static function on_deleted( $order_id ): void {
		foreach ( Services::sales()->for_order( (int) $order_id ) as $sale ) {
			if ( $sale->is_granted() ) {
				self::attempt( static fn() => Services::sales()->record_cancelled( $sale->order_item_id, Actor::system() ) );
			}
		}
	}

	public static function on_deleted_post( $post_id, $post = null ): void {
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
		if ( 'shop_order' === $type ) {
			self::on_deleted( (int) $post_id );
		}
	}

	public static function grant_order( \WC_Order $order ): array {
		$lines = Lines::order_lines( $order );
		if ( array() === $lines ) {
			return array();
		}
		$order_id = (int) $order->get_id();
		$customer = (int) $order->get_customer_id();
		if ( $customer <= 0 ) {
			if ( ! isset( self::$noted[ $order_id ] ) ) {
				self::$noted[ $order_id ] = true;
				$order->add_order_note( __( 'Rooster LMS: this order has no customer account, so its courses are not given yet. They are given once an account proves it owns the billing e-mail (a confirmed registration, or the claim link e-mailed to that address).', 'rooster-lms' ) );
			}
			return array();
		}
		$recorded = array();
		foreach ( Services::sales()->for_order( $order_id ) as $sale ) {
			$recorded[ $sale->order_item_id ] = $sale;
		}
		$paid_at = Compat::utc( $order->get_date_paid() );
		$placed  = Compat::utc( $order->get_date_created() );
		$granted = array();
		$failed  = array();
		$over    = array();
		$out     = $recorded;
		foreach ( $lines as $item_id => $line ) {
			if ( isset( $recorded[ $item_id ] ) ) {
				continue;
			}
			$name = (string) $line['item']->get_name();
			if ( ! $line['offer'] instanceof Offer ) {
				$failed[] = $name;
				continue;
			}
			if ( self::line_fully_refunded( $order, $item_id ) ) {
				continue;
			}
			$sale = self::attempt( static fn() => Services::sales()->record_paid( new SaleLine( $item_id, $order_id, $customer, $line['offer']->id, $line['qty'], $paid_at, $placed ), Actor::system() ) );
			if ( ! $sale instanceof Sale ) {
				$failed[] = $name;
				continue;
			}
			$out[ $item_id ] = $sale;
			if ( $sale->is_granted() ) {
				$granted[] = $name;
				if ( 0 !== ( $sale->flags & Sale::FLAG_OVERSOLD ) ) {
					$over[] = $name;
				}
			}
		}
		if ( array() !== $granted ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: product names. */
					__( 'Rooster LMS: access given for %s.', 'rooster-lms' ),
					implode( ', ', $granted )
				)
			);
		}
		if ( array() !== $over ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: product names. */
					__( 'Rooster LMS: %s was paid after the course had no places left. The learner has access; check the course capacity.', 'rooster-lms' ),
					implode( ', ', $over )
				)
			);
		}
		if ( array() !== $failed ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: product names. */
					__( 'Rooster LMS: access could not be given for %s (the offer is paused or needs Rooster LMS Pro). Resume the offer, then set the order to Processing or Completed again.', 'rooster-lms' ),
					implode( ', ', $failed )
				)
			);
		}
		return $out;
	}

	public static function attach_guest_orders( $user_id ): int {
		return GuestClaim::attach_verified( (int) $user_id );
	}

	private static function attempt( callable $work ): mixed {
		try {
			return $work();
		} catch ( DomainError $e ) {
			self::log( $e->error->value . ':' . (string) ( $e->data['reason'] ?? '' ) );
		} catch ( DbError $e ) {
			self::log( 'db' );
		}
		return null;
	}

	private static function line_name( \WC_Order $order, int $item_id ): string {
		$item = $order->get_item( $item_id );
		return $item instanceof \WC_Order_Item ? (string) $item->get_name() : '#' . $item_id;
	}

	private static function log( string $what ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( 'sale ' . $what, array( 'source' => 'rooster-lms' ) );
		}
	}

	public static function forget(): void {
		self::$noted = array();
	}
}
