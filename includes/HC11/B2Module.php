<?php

namespace RoosterLMS\HC11;

defined( 'ABSPATH' ) || exit;

final class B2Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action(
			'rest_api_init',
			static function (): void {
				( new \RoosterLMS\Rest\MeOrganisationsController() )->register_routes();
			}
		);
		add_action( 'template_redirect', array( \RoosterLMS\Account\OrgChoice::class, 'remember_request' ), 6 );
	}
}
