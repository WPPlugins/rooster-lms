<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class H5PModule {

	public function register(): void {
		( new Health() )->register();
		( new Privacy() )->register();
		\RoosterLMS\Activities\Results::register( Results::PROVIDER, new Results() );
		( new H5PProvider() )->register();
		Player::hooks();
		Bundle::hooks();
		Stage::hooks();
		( new Cron() )->register();
		Editor::hooks();
	}
}
