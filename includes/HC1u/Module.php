<?php

namespace RoosterLMS\HC1u;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Render\OrgStructure;
use RoosterLMS\Rest\LevelsController;
use RoosterLMS\Rest\RoleAssignmentsController;
use RoosterLMS\Rest\UnitsController;

defined( 'ABSPATH' ) || exit;

final class Module {

	public const BLOCK = 'org-structure';

	public const SHORTCODE = 'rooster_lms_org_structure';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		( new \RoosterLMS\Admin\UnitActions() )->register();
		add_action( 'init', array( self::class, 'register_block' ), 20 );
		add_action( 'init', array( self::class, 'add_shortcode' ) );
		add_filter( 'rooster_lms_elementor_blocks', array( self::class, 'elementor_blocks' ) );
		add_action( 'template_redirect', array( self::class, 'no_cache' ), 0 );
	}

	public static function routes(): void {
		( new UnitsController() )->register_routes();
		( new LevelsController() )->register_routes();
		( new RoleAssignmentsController() )->register_routes();
	}

	public static function register_block(): void {
		$dir = BlockRegistry::build_dir() . self::BLOCK;
		if ( ! is_file( $dir . '/block.json' ) || BlockRegistry::is_registered( self::BLOCK ) ) {
			return;
		}
		$type = register_block_type( $dir, array( 'render_callback' => array( OrgStructure::class, 'render' ) ) );
		if ( false === $type ) {
			return;
		}
		$handle = generate_block_asset_handle( 'rooster-lms/' . self::BLOCK, 'editorScript' );
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_set_script_translations( $handle, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		}
	}

	public static function add_shortcode(): void {
		add_shortcode( self::SHORTCODE, array( OrgStructure::class, 'shortcode' ) );
	}

	public static function elementor_blocks( $blocks ) {
		if ( is_array( $blocks ) && ! in_array( self::BLOCK, $blocks, true ) ) {
			$blocks[] = self::BLOCK;
		}
		return $blocks;
	}

	public static function no_cache(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$object = get_queried_object();
		if ( ! $object instanceof \WP_Post || ! has_shortcode( (string) $object->post_content, self::SHORTCODE ) ) {
			return;
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
		Interactivity::no_page_cache();
	}
}
