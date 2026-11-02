<?php

namespace RoosterLMS\MA;

defined( 'ABSPATH' ) || exit;

final class GModule {

	public function register(): void {
		\RoosterLMS\Points\Awards::register();
		\RoosterLMS\Points\SessionLimit::register();
		add_filter( 'rooster_lms_user_data_tables', array( \RoosterLMS\Points\Privacy::class, 'registry' ) );
	}
}
