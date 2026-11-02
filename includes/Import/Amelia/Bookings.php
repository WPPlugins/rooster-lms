<?php

namespace RoosterLMS\Import\Amelia;

defined( 'ABSPATH' ) || exit;

final class Bookings {

	private static array $memo = array();

	public array $rows = array();

	public array $customers = array();

	public array $orphan_items = array();

	public static function of( Plan $plan ): self {
		$hash = sha1( (string) wp_json_encode( $plan->config ) );
		if ( ! isset( self::$memo[ $hash ] ) ) {
			self::$memo[ $hash ] = self::build( $plan );
		}
		return self::$memo[ $hash ];
	}

	public static function forget(): void {
		self::$memo = array();
	}

	private static function build( Plan $plan ): self {
		$out       = new self();
		$periods   = Tables::periods();
		$customers = Tables::customers();
		$links     = Tables::booking_periods();
		$payments  = Tables::payments();
		$bookings  = Tables::bookings();
		$orders    = Tables::orders( array_column( $payments, 'order_id' ) );
		$items     = Tables::order_items( array_column( $payments, 'order_item_id' ) );
		$paid_item = array();
		foreach ( $bookings as $id => $b ) {
			$pids  = $links[ $id ] ?? array();
			$event = 0;
			foreach ( $pids as $pid ) {
				$event = (int) ( $periods[ $pid ]['event'] ?? 0 );
				if ( $event > 0 ) {
					break;
				}
			}
			$pay   = $payments[ $id ] ?? null;
			$order = null !== $pay && $pay['order_id'] > 0 ? ( $orders[ $pay['order_id'] ] ?? null ) : null;
			$link  = 'none';
			if ( null !== $pay && $pay['order_item_id'] > 0 ) {
				$paid_item[ $pay['order_item_id'] ] = true;
				if ( null === $order || ! isset( $items[ $pay['order_item_id'] ] ) ) {
					$link = 'deleted';
				} elseif ( ! in_array( $order['status'], Tables::PAID_ORDER_STATUSES, true ) ) {
					$link = 'unpaid';
				} else {
					$link = 'ok';
				}
			}
			$reason = '';
			if ( 'approved' !== $b['status'] ) {
				$reason = 'status_' . sanitize_key( '' !== $b['status'] ? $b['status'] : 'none' );
			} elseif ( ! isset( $customers[ $b['customer'] ] ) ) {
				$reason = 'no_customer';
			} elseif ( 0 === $event ) {
				$reason = 'no_event';
			} elseif ( ! isset( $plan->targets[ $event ] ) ) {
				$reason = 'event_skipped';
			}
			$out->rows[ $id ] = $b + array(
				'event'         => $event,
				'periods'       => $pids,
				'payment'       => $pay,
				'order_link'    => $link,
				'order_id'      => null !== $pay ? (int) $pay['order_id'] : 0,
				'order_item_id' => null !== $pay ? (int) $pay['order_item_id'] : 0,
				'order_status'  => null !== $order ? (string) $order['status'] : '',
				'reason'        => $reason,
			);
		}
		foreach ( Tables::booking_items() as $item => $event ) {
			if ( ! isset( $paid_item[ $item ] ) ) {
				$out->orphan_items[ $item ] = $event;
			}
		}
		$by_email = (bool) $plan->config['match_email'];
		foreach ( $out->rows as $id => $row ) {
			if ( '' !== $row['reason'] ) {
				continue;
			}
			$cid = (int) $row['customer'];
			if ( ! isset( $out->customers[ $cid ] ) ) {
				$c                      = $customers[ $cid ];
				$out->customers[ $cid ] = array(
					'id'         => $cid,
					'resolution' => '',
					'user'       => 0,
					'email'      => (string) $c['email'],
					'first_name' => (string) $c['first_name'],
					'last_name'  => (string) $c['last_name'],
					'wp_user'    => (int) $c['wp_user'],
					'locale'     => '',
					'bookings'   => array(),
					'orders'     => array(),
				);
			}
			$out->customers[ $cid ]['bookings'][] = $id;
			if ( '' !== (string) $row['locale'] ) {
				$out->customers[ $cid ]['locale'] = (string) $row['locale'];
			}
			if ( $row['order_id'] > 0 && isset( $orders[ $row['order_id'] ] ) ) {
				$out->customers[ $cid ]['orders'][] = $orders[ $row['order_id'] ];
			}
		}
		$mapped = array() === $out->customers ? array() : ( new \RoosterLMS\Import\Ledger( AmeliaSource::ID ) )->get_many( 'customer', array_map( 'strval', array_keys( $out->customers ) ) );
		foreach ( $out->customers as $cid => $c ) {
			$entry = $mapped[ (string) $cid ] ?? null;
			if ( null !== $entry && get_userdata( $entry->object_id ) instanceof \WP_User ) {
				$c['resolution']        = 'imported';
				$c['user']              = $entry->object_id;
				$out->customers[ $cid ] = $c;
				continue;
			}
			$out->customers[ $cid ] = self::resolve( $c, $by_email );
		}
		foreach ( $out->rows as $id => $row ) {
			if ( '' === $row['reason'] && in_array( $out->customers[ (int) $row['customer'] ]['resolution'], array( 'email_taken', 'no_email' ), true ) ) {
				$out->rows[ $id ]['reason'] = 'customer_' . $out->customers[ (int) $row['customer'] ]['resolution'];
			}
		}
		return $out;
	}

	private static function resolve( array $c, bool $by_email ): array {
		if ( $c['wp_user'] > 0 && get_userdata( (int) $c['wp_user'] ) instanceof \WP_User ) {
			$c['resolution'] = 'external';
			$c['user']       = (int) $c['wp_user'];
			return $c;
		}
		foreach ( $c['orders'] as $order ) {
			if ( $order['customer_id'] > 0 && get_userdata( (int) $order['customer_id'] ) instanceof \WP_User ) {
				$c['resolution'] = 'order';
				$c['user']       = (int) $order['customer_id'];
				return $c;
			}
		}
		if ( '' === $c['email'] ) {
			foreach ( $c['orders'] as $order ) {
				if ( is_email( $order['billing_email'] ) ) {
					$c['email'] = (string) $order['billing_email'];
					break;
				}
			}
		}
		if ( '' === $c['email'] || ! is_email( $c['email'] ) ) {
			$c['resolution'] = 'no_email';
			return $c;
		}
		$existing = email_exists( $c['email'] );
		if ( false !== $existing ) {
			$c['resolution'] = $by_email ? 'email' : 'email_taken';
			$c['user']       = $by_email ? (int) $existing : 0;
			return $c;
		}
		$c['resolution'] = 'create';
		return $c;
	}

	public function counts(): array {
		$out = array(
			'bookings'       => count( $this->rows ),
			'approved'       => 0,
			'import'         => 0,
			'order_linked'   => 0,
			'order_deleted'  => 0,
			'order_unpaid'   => 0,
			'no_order'       => 0,
			'orphan_items'   => count( $this->orphan_items ),
			'payment_unpaid' => 0,
		);
		foreach ( $this->rows as $row ) {
			if ( 'approved' === $row['status'] ) {
				++$out['approved'];
			}
			if ( '' !== $row['reason'] ) {
				$out[ $row['reason'] ] = ( $out[ $row['reason'] ] ?? 0 ) + 1;
				continue;
			}
			++$out['import'];
			if ( 'ok' === $row['order_link'] ) {
				++$out['order_linked'];
			} elseif ( 'deleted' === $row['order_link'] ) {
				++$out['order_deleted'];
			} elseif ( 'unpaid' === $row['order_link'] ) {
				++$out['order_unpaid'];
			} else {
				++$out['no_order'];
			}
			if ( null !== $row['payment'] && 'paid' !== $row['payment']['status'] ) {
				++$out['payment_unpaid'];
			}
		}
		return $out;
	}
}
