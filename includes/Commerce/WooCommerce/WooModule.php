<?php

namespace RoosterLMS\Commerce\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class WooModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		( new Granting() )->register();
		( new Checkout() )->register();
		( new StockMirror() )->register();
		( new BuyerView() )->register();
		( new BuyButton() )->register();
		( new AccountOrders() )->register();
		( new PlanPrice() )->register();
		( new OversoldNotice() )->register();
		( new SalesPage() )->register();
		( new SellBox() )->register();
		( new ProductPanel() )->register();
		( new StaffAdminAccess() )->register();
		( new ArchivedProducts() )->register();
	}

	public static function registered(): bool {
		return self::$registered;
	}
}
