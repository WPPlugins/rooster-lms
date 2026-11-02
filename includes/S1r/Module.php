<?php

namespace RoosterLMS\S1r;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Registration\Front\ConfirmPage;
use RoosterLMS\Registration\Front\RegisterBlock;
use RoosterLMS\Registration\Front\Submission;
use RoosterLMS\Registration\Front\Urls;
use RoosterLMS\Rest\RegisterController;

defined( 'ABSPATH' ) || exit;

final class Module {

	public function register(): void {
		if ( false !== has_action( 'rest_api_init', array( self::class, 'rest' ) ) ) {
			return;
		}
		add_action( 'init', array( self::class, 'init' ) );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		add_filter( 'register_url', array( Urls::class, 'filter_register_url' ) );
		add_action( 'login_form_register', array( Urls::class, 'redirect_login_register' ), 1 );
		add_filter( 'login_message', array( Urls::class, 'login_message' ) );
		add_action( 'admin_post_nopriv_' . Submission::ACTION, array( Submission::class, 'handle_post' ) );
		add_action( 'admin_post_' . Submission::ACTION, array( Submission::class, 'handle_post' ) );
		add_filter( 'rooster_lms_elementor_blocks', array( self::class, 'elementor_blocks' ) );
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ) );
		( new ConfirmPage() )->register();
		if ( is_admin() ) {
			( new AdminPage() )->register();
		}
	}

	public static function init(): void {
		add_shortcode( RegisterBlock::SHORTCODE, array( RegisterBlock::class, 'shortcode' ) );
		$dir      = BlockRegistry::build_dir() . RegisterBlock::NAME;
		$registry = \WP_Block_Type_Registry::get_instance();
		if ( ! is_file( $dir . '/block.json' ) || $registry->is_registered( 'rooster-lms/' . RegisterBlock::NAME ) ) {
			return;
		}
		$type = register_block_type( $dir, array( 'render_callback' => array( RegisterBlock::class, 'render' ) ) );
		if ( false === $type ) {
			return;
		}
		RegisterBlock::$view_modules  = array_values( array_map( 'strval', (array) $type->view_script_module_ids ) );
		$type->view_script_module_ids = array();
		$handle                       = generate_block_asset_handle( 'rooster-lms/' . RegisterBlock::NAME, 'editorScript' );
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_set_script_translations( $handle, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		}
	}

	public static function rest(): void {
		( new RegisterController() )->register_routes();
	}

	public static function elementor_blocks( $blocks ): array {
		$blocks   = is_array( $blocks ) ? array_values( array_map( 'strval', $blocks ) ) : array();
		$blocks[] = RegisterBlock::NAME;
		return array_values( array_unique( $blocks ) );
	}

	public static function removable_query_args( $args ): array {
		return array_values( array_unique( array_merge( (array) $args, array( Urls::STATUS_ARG, AdminPage::NOTICE_ARG ) ) ) );
	}
}
