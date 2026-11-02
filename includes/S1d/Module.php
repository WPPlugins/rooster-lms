<?php

namespace RoosterLMS\S1d;

use RoosterLMS\Commerce\WooCommerce\Compat;
use RoosterLMS\Commerce\WooCommerce\WooModule;

defined( 'ABSPATH' ) || exit;

final class Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'before_woocommerce_init', array( Compat::class, 'declare_features' ) );
		if ( did_action( 'plugins_loaded' ) ) {
			self::boot();
		} else {
			add_action( 'plugins_loaded', array( self::class, 'boot' ), 20 );
		}
	}

	public static function boot(): void {
		if ( Compat::active() ) {
			( new WooModule() )->register();
		}
	}
}
