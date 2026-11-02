<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Admin\Request as AdminRequest;
use RoosterLMS\Commerce\Sale;

defined( 'ABSPATH' ) || exit;

final class OversoldNotice {

	public const TRANSIENT = 'rooster_lms_oversold_sales';

	public const DISMISS = 'rooster_lms_oversold_dismiss';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_sale_changed', array( self::class, 'on_sale_changed' ), 20, 3 );
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS, array( self::class, 'dismiss' ) );
	}

	public static function on_sale_changed( $sale_id, $state = '', $flags = 0 ): void {
		if ( 'granted' !== (string) $state || 0 === ( (int) $flags & Sale::FLAG_OVERSOLD ) ) {
			return;
		}
		$ids   = self::ids();
		$ids[] = (int) $sale_id;
		set_transient( self::TRANSIENT, array_slice( array_values( array_unique( $ids ) ), -50 ), 30 * DAY_IN_SECONDS );
	}

	public static function ids(): array {
		$ids = get_transient( self::TRANSIENT );
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	public static function render(): void {
		if ( ! current_user_can( SalesPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's shop-manager capability.
			return;
		}
		$ids = self::ids();
		if ( array() === $ids ) {
			return;
		}
		$dismiss = wp_nonce_url( add_query_arg( 'action', self::DISMISS, admin_url( 'admin-post.php' ) ), self::DISMISS );
		printf(
			'<div class="notice notice-warning rooster-lms-oversold"><p>%1$s <a href="%2$s">%3$s</a> · <a href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of paid order lines. */
					_n( '%d paid course place was given after the course had no places left.', '%d paid course places were given after their course had no places left.', count( $ids ), 'rooster-lms' ),
					count( $ids )
				)
			),
			esc_url( SalesPage::url( array( 'flag' => 'oversold' ) ) ),
			esc_html__( 'See the sales', 'rooster-lms' ),
			esc_url( $dismiss ),
			esc_html__( 'Dismiss', 'rooster-lms' )
		);
	}

	public static function dismiss(): void {
		if ( ! current_user_can( SalesPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's shop-manager capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		AdminRequest::check_referer( self::DISMISS );
		delete_transient( self::TRANSIENT );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( wp_get_referer() ? wp_get_referer() : admin_url() ) );
		exit;
	}
}
