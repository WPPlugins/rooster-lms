<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Live\Visibility;

defined( 'ABSPATH' ) || exit;

final class StaffAdminAccess {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'woocommerce_prevent_admin_access', array( self::class, 'prevent' ) );
		add_filter( 'woocommerce_disable_admin_bar', array( self::class, 'prevent' ) );
	}

	public static function prevent( $prevent ): bool {
		if ( ! $prevent ) {
			return false;
		}
		if ( ! is_user_logged_in() ) {
			return true;
		}
		if ( current_user_can( Visibility::SCREEN_CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Rooster's staff capability (map_meta_cap).
			return false;
		}
		foreach ( \RoosterLMS\Core\Capabilities::SITE as $cap ) {
			if ( current_user_can( $cap ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Rooster's site capabilities.
				return false;
			}
		}
		return true;
	}
}
