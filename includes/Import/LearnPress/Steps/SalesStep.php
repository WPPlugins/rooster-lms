<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Woo\SalesStep as WooSalesStep;
use RoosterLMS\Import\Lms\Woo\WooStore;

defined( 'ABSPATH' ) || exit;

final class SalesStep extends WooSalesStep {

	private array $orders = array();

	private function woo_orders( ImportContext $c ): array {
		if ( ! isset( $this->orders[ $c->run->id ] ) ) {
			global $wpdb;
			$out = array();
			foreach ( Db::rows( "SELECT m.post_id, m.meta_value FROM %i m JOIN %i p ON p.ID = m.post_id AND p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') WHERE m.meta_key = '_woo_order_id' ORDER BY m.post_id", $wpdb->postmeta, $wpdb->posts, Reader::ORDER ) as $row ) {
				$woo = RawReader::int( $row['meta_value'] );
				if ( $woo > 0 ) {
					$out[ (int) $row['post_id'] ] = $woo;
				}
			}
			$this->orders = array( $c->run->id => $out );
		}
		return $this->orders[ $c->run->id ];
	}

	protected function products( ImportContext $c ): array {
		$orders = $this->woo_orders( $c );
		if ( array() === $orders ) {
			return array();
		}
		$out      = array();
		$packages = array();
		foreach ( Reader::order_lines( array_keys( $orders ) ) as $lines ) {
			foreach ( $lines as $line ) {
				if ( Reader::COURSE === $line['type'] && (int) $line['course'] > 0 ) {
					$out[ (int) $line['course'] ] = array( 'posts' => array( (int) $line['course'] ) );
				} elseif ( Reader::PACKAGE === $line['type'] && (int) $line['item'] > 0 ) {
					$packages[] = (int) $line['item'];
				}
			}
		}
		if ( array() !== $packages ) {
			$meta  = Reader::meta( $packages, PlansStep::COURSE_KEYS );
			$plans = $c->ledger->get_many( 'plan', array_map( 'strval', $packages ) );
			foreach ( RawReader::ids( $packages ) as $package ) {
				$posts = array();
				foreach ( PlansStep::COURSE_KEYS as $key ) {
					$posts = array() !== $posts ? $posts : Reader::id_list( $meta[ $package ][ $key ] ?? array() );
				}
				$out[ $package ] = array(
					'posts'  => $posts,
					'plan'   => isset( $plans[ (string) $package ] ) ? $plans[ (string) $package ]->object_id : 0,
					'bundle' => (string) $package,
				);
			}
		}
		return $out;
	}

	protected function lines( ImportContext $c, array $products, int $after, int $limit ): array {
		unset( $products );
		return WooStore::lines_of_orders( array_values( $this->woo_orders( $c ) ), $after, $limit );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( ! $c->dry_run && $c->run->id > 0 && 'none' !== $this->option( $c, 'import_orders' ) && WooStore::available() ) {
			$named   = array_values( array_unique( $this->woo_orders( $c ) ) );
			$missing = count( array_diff( $named, array_keys( WooStore::orders( $named ) ) ) );
			if ( $missing > 0 ) {
				$this->finding( $c, 'woo_order_missing', ImportObject::SALE, 0, array( 'count' => $missing ) );
			}
		}
		return parent::finalise( $c, $cursor, $deadline );
	}
}
