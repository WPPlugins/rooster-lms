<?php

namespace RoosterLMS\HC11;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Render\OrgOfferings;
use RoosterLMS\Blocks\Tables\PortalOfferingsTable;

defined( 'ABSPATH' ) || exit;

final class EModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_portal_tabs', array( OrgOfferings::class, 'tab' ), 5 );
		add_filter( 'rooster_lms_data_tables', array( self::class, 'tables' ) );
		add_action( 'init', array( self::class, 'register_block' ), 20 );
	}

	public static function tables( $tables ) {
		if ( is_array( $tables ) ) {
			$tables[ PortalOfferingsTable::ID ] = PortalOfferingsTable::class;
		}
		return $tables;
	}

	public static function register_block(): void {
		$dir = BlockRegistry::build_dir() . OrgOfferings::BLOCK;
		if ( ! is_file( $dir . '/block.json' ) || BlockRegistry::is_registered( OrgOfferings::BLOCK ) ) {
			return;
		}
		$type = register_block_type( $dir, array( 'render_callback' => array( OrgOfferings::class, 'render' ) ) );
		if ( false === $type ) {
			return;
		}
		$handle = generate_block_asset_handle( 'rooster-lms/' . OrgOfferings::BLOCK, 'editorScript' );
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_set_script_translations( $handle, 'rooster-lms', ROOSTER_LMS_DIR . 'languages' );
		}
	}
}
