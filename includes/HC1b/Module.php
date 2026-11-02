<?php

namespace RoosterLMS\HC1b;

use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_unit_changed', array( self::class, 'on_unit_changed' ), 1, 0 );
	}

	public static function on_unit_changed(): void {
		OrgScope::forget();
	}
}
