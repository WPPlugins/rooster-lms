<?php

namespace RoosterLMS\Import\Posts;

defined( 'ABSPATH' ) || exit;

final class ImportHooks {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_import_sources', array( PersonsSource::class, 'add' ) );
		if ( is_admin() ) {
			( new PersonsPage() )->register();
		}
		( new \RoosterLMS\Persons\LegacyRedirects() )->register();
	}
}
