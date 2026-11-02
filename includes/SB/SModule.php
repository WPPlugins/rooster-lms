<?php

namespace RoosterLMS\SB;

defined( 'ABSPATH' ) || exit;

final class SModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
	}
}
