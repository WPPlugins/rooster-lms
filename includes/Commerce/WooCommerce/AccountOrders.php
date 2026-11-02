<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Account\Section;

defined( 'ABSPATH' ) || exit;

final class AccountOrders {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_account_sections', array( self::class, 'sections' ) );
	}

	public static function sections( $sections ): array {
		$sections = is_array( $sections ) ? $sections : array();
		$url      = self::url();
		if ( '' !== $url ) {
			$sections[] = new Section( 'orders', __( 'Orders', 'rooster-lms' ), 'account', 'learner', 20, static fn(): bool => true, null, null, 'list', $url );
		}
		return $sections;
	}

	public static function url(): string {
		if ( ! function_exists( 'wc_get_page_id' ) || ! function_exists( 'wc_get_account_endpoint_url' ) || wc_get_page_id( 'myaccount' ) <= 0 ) {
			return '';
		}
		return (string) wc_get_account_endpoint_url( 'orders' );
	}
}
