<?php

namespace RoosterLMS\OW;

defined( 'ABSPATH' ) || exit;

final class SModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		\RoosterLMS\Orgs\Wizard\CategoryLinks::register();
		add_filter( 'rooster_lms_run_handlers', array( self::class, 'run_handlers' ) );
	}

	public static function run_handlers( $handlers ) {
		if ( ! is_array( $handlers ) ) {
			return $handlers;
		}
		$handlers[] = new \RoosterLMS\Orgs\Wizard\WizardRunHandler();
		$handlers[] = new \RoosterLMS\Orgs\Wizard\WizardUndoHandler();
		return $handlers;
	}
}
