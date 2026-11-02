<?php

namespace RoosterLMS\OW;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\OrgWizardHandlers;
use RoosterLMS\Admin\OrgWizardLinks;
use RoosterLMS\Admin\Request;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class UModule {

	public const STYLE = 'rooster-lms-org-wizard';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		foreach ( OrgWizardHandlers::ACTIONS as $action => $method ) {
			add_action(
				'admin_post_' . $action,
				static function () use ( $method ): void {
					( new OrgWizardHandlers() )->$method();
				}
			);
		}
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ), 2 );
		add_action( 'admin_notices', array( OrgWizardLinks::class, 'home_notice' ) );
	}

	public static function enqueue(): void {
		if ( AdminModule::ORGS_SLUG !== Request::page() || ( OrgWizardLinks::ACTION !== Request::key( 'action' ) && Request::int( 'run' ) <= 0 ) ) {
			return;
		}
		wp_enqueue_style( self::STYLE, plugins_url( 'assets/admin/org-wizard.css', ROOSTER_LMS_FILE ), array( Assets::ADMIN_STYLE ), ROOSTER_LMS_VERSION );
		wp_enqueue_script( self::STYLE, plugins_url( 'assets/admin/org-wizard.js', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
	}
}
