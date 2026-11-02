<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Woo\SalesStep as WooSalesStep;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class SalesStep extends WooSalesStep {

	protected function products( ImportContext $c ): array {
		global $wpdb;
		$rows    = Db::rows( 'SELECT m.post_id, m.meta_value, p.post_type FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s ORDER BY m.meta_id', $wpdb->postmeta, $wpdb->posts, Schema::M_PRODUCT );
		$bundles = array();
		$out     = array();
		foreach ( $rows as $row ) {
			$product = RawReader::int( $row['meta_value'] );
			if ( $product <= 0 ) {
				continue;
			}
			if ( Schema::BUNDLE === (string) $row['post_type'] ) {
				$bundles[ (int) $row['post_id'] ] = $product;
				continue;
			}
			$out[ $product ]          ??= array( 'posts' => array() );
			$out[ $product ]['posts'][] = (int) $row['post_id'];
		}
		if ( array() !== $bundles ) {
			$meta  = RawReader::post_meta( array_keys( $bundles ), array( Schema::M_BUNDLE_COURSES ) );
			$plans = $c->ledger->get_many( 'bundle', array_map( 'strval', array_keys( $bundles ) ) );
			foreach ( $bundles as $bundle => $product ) {
				$out[ $product ] = array(
					'posts'  => RawReader::ids( explode( ',', RawReader::str( $meta[ $bundle ][ Schema::M_BUNDLE_COURSES ] ?? '' ) ) ),
					'plan'   => isset( $plans[ (string) $bundle ] ) ? $plans[ (string) $bundle ]->object_id : 0,
					'bundle' => (string) $bundle,
				);
			}
		}
		return $out;
	}
}
