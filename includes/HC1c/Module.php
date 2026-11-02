<?php

namespace RoosterLMS\HC1c;

use RoosterLMS\Admin\OrgOfferings;
use RoosterLMS\Invitations\Outcomes;
use RoosterLMS\Rest\HistoryController;
use RoosterLMS\Rest\InvitationFunnelController;
use RoosterLMS\Rest\OfferingsController;

defined( 'ABSPATH' ) || exit;

final class Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		Outcomes::register();
		RoosterOneEvents::register();
		if ( is_admin() ) {
			( new OrgOfferings() )->register();
		}
	}

	public static function routes(): void {
		( new OfferingsController() )->register_routes();
		( new HistoryController() )->register_routes();
		( new InvitationFunnelController() )->register_routes();
	}
}
