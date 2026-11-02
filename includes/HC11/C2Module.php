<?php

namespace RoosterLMS\HC11;

defined( 'ABSPATH' ) || exit;

final class C2Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
	}
}
