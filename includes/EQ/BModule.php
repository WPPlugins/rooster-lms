<?php

namespace RoosterLMS\EQ;

use RoosterLMS\Live\MaterialQr\MaterialQrRoute;
use RoosterLMS\Live\MaterialQr\QrActions;
use RoosterLMS\Live\MaterialQr\SignInLink;
use RoosterLMS\Rest\MaterialQrController;

defined( 'ABSPATH' ) || exit;

final class BModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		( new MaterialQrRoute() )->register();
		( new SignInLink() )->register();
		( new QrActions() )->register();
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		( new MaterialQrController() )->register_routes();
	}
}
