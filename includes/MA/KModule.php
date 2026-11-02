<?php

namespace RoosterLMS\MA;

use RoosterLMS\Blocks\OrgContext;
use RoosterLMS\Blocks\Render\OrgFavourites;
use RoosterLMS\Community\Notices;
use RoosterLMS\Community\Privacy;
use RoosterLMS\Community\Waitlist;

defined( 'ABSPATH' ) || exit;

final class KModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		Notices::register();
		Privacy::register();
		Waitlist::register();
		add_filter( OrgContext::TABS_FILTER, array( OrgFavourites::class, 'tab' ), 6 );
	}
}
