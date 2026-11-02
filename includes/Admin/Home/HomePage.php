<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Admin\AdminModule;

defined( 'ABSPATH' ) || exit;

final class HomePage {

	public const SLUG = 'rooster-lms-home';

	private static array $exists = array();

	public static function url(): string {
		return AdminModule::page_url( self::SLUG );
	}

	public static function exists(): bool {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return false;
		}
		if ( ! isset( self::$exists[ $user ] ) ) {
			self::$exists[ $user ] = Registry::any_available();
		}
		return self::$exists[ $user ];
	}

	public static function forget(): void {
		self::$exists = array();
	}
}
