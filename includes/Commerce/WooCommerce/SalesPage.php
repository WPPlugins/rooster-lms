<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\UI\Admin\Card;
use RoosterLMS\UI\Admin\Page;
use RoosterLMS\UI\DataTable;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class SalesPage {

	public const SLUG = 'rooster-lms-sales';

	public const CAP = 'manage_woocommerce';

	public const PAGE = 'sales';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_menu', array( $this, 'admin_menu' ), 20 );
		add_filter( 'rooster_lms_data_tables', array( self::class, 'tables' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function enqueue( $hook_suffix ): void {
		if ( ! is_string( $hook_suffix ) || ! str_ends_with( $hook_suffix, '_page_' . self::SLUG ) ) {
			return;
		}
		\RoosterLMS\UI\Assets::enqueue_admin();
		wp_enqueue_style( \RoosterLMS\UI\Assets::ADMIN_STYLE );
	}

	public static function tables( $tables ): array {
		$tables                   = is_array( $tables ) ? $tables : array();
		$tables[ SalesTable::ID ] = SalesTable::class;
		return $tables;
	}

	public function admin_menu(): void {
		add_submenu_page( AdminModule::PARENT, __( 'Sales', 'rooster-lms' ), __( 'Sales', 'rooster-lms' ), self::CAP, self::SLUG, \RoosterLMS\UI\Admin\Page::screen( array( $this, 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's shop-manager capability.
	}

	public static function url( array $args = array() ): string {
		return AdminModule::page_url( self::SLUG, $args );
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's shop-manager capability.
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Page::open(
			self::PAGE,
			array(
				'class'   => 'rooster-lms-sales',
				'actions' => Ui::button(
					__( 'Products', 'rooster-lms' ),
					'outline',
					array(
						'href' => admin_url( 'edit.php?post_type=product' ),
						'size' => 'sm',
					)
				),
			)
		);
		Card::open( self::PAGE, 'list', array( 'flush' => true ) );
		DataTable::display( new SalesTable() );
		Card::footer();
		Card::note( __( 'Access starts when an order is Processing or Completed and ends when its line is refunded in full, the order is cancelled or deleted, or its access days run out.', 'rooster-lms' ) );
		Card::close();
		Page::close();
	}
}
