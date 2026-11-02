<?php

namespace RoosterLMS\Import\Legacy;

use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class PortalAlias {

	public const TAG = 'lms_company_portal';

	public const LIVE_TAG = 'om_latest_conference';

	private const RENDERER = array( 'RoosterLMS\\Blocks\\Shortcodes', 'portal' );

	private const LIVE_RENDERER = array( 'RoosterLMS\\Blocks\\Shortcodes', 'live_next' );

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		if ( did_action( 'init' ) ) {
			self::add();
			return;
		}
		add_action( 'init', array( self::class, 'add' ), 99 );
	}

	public static function add(): void {
		if ( ! Settings::get( 'lms_portal_alias' ) ) {
			return;
		}
		if ( ! shortcode_exists( self::TAG ) && is_callable( self::RENDERER ) ) {
			add_shortcode( self::TAG, array( self::class, 'render' ) );
		}
		if ( ! shortcode_exists( self::LIVE_TAG ) && is_callable( self::LIVE_RENDERER ) ) {
			add_shortcode( self::LIVE_TAG, self::LIVE_RENDERER );
		}
	}

	public static function render( $atts = array() ): string {
		if ( ! is_callable( self::RENDERER ) ) {
			return '';
		}
		$atts = is_array( $atts ) ? $atts : array();
		return (string) call_user_func( self::RENDERER, $atts );
	}
}
