<?php

namespace RoosterLMS\Commerce\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Compat {

	public const FEATURES = array( 'custom_order_tables', 'cart_checkout_blocks' );

	public static function active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_order' ) && function_exists( 'wc_get_product' );
	}

	public static function declare_features(): array {
		$out = array();
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
			return $out;
		}
		$file = defined( 'ROOSTER_LMS_FILE' ) ? (string) ROOSTER_LMS_FILE : ROOSTER_LMS_DIR . 'rooster-lms.php';
		foreach ( self::FEATURES as $feature ) {
			$out[ $feature ] = (bool) \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( $feature, $file, true );
		}
		return $out;
	}

	public static function order_edit_url( int $order_id ): string {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) ) {
			return (string) \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $order_id );
		}
		return admin_url( 'post.php?post=' . $order_id . '&action=edit' );
	}

	public static function utc( $date ): string {
		return $date instanceof \DateTimeInterface ? gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ) : '';
	}
}
