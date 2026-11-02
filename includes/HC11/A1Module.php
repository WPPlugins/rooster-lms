<?php

namespace RoosterLMS\HC11;

defined( 'ABSPATH' ) || exit;

final class A1Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action(
			'rest_api_init',
			static function (): void {
				( new \RoosterLMS\Rest\PlacementsController() )->register_routes();
			}
		);
	}
}
