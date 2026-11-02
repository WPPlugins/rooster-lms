<?php

namespace RoosterLMS\EQ;

use RoosterLMS\Attendance\DoorCheckin;
use RoosterLMS\Attendance\DoorRoute;
use RoosterLMS\Attendance\TicketView;
use RoosterLMS\Rest\DoorController;

defined( 'ABSPATH' ) || exit;

final class AModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		( new DoorRoute() )->register();
		TicketView::register();
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'rooster_lms_registered', array( DoorCheckin::class, 'registered' ), 20, 1 );
	}

	public static function routes(): void {
		( new DoorController() )->register_routes();
	}
}
