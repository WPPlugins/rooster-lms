<?php

namespace RoosterLMS\HC11;

defined( 'ABSPATH' ) || exit;

final class C1Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		( new \RoosterLMS\Rest\StructureController() )->register_routes();
	}
}
