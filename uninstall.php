<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/Autoloader.php';
\RoosterLMS\Autoloader::register();

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $rooster_lms_site_id ) {
		switch_to_blog( (int) $rooster_lms_site_id );
		\RoosterLMS\Core\Uninstaller::run_site();
		restore_current_blog();
	}
} else {
	\RoosterLMS\Core\Uninstaller::run_site();
}
