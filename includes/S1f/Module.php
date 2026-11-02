<?php

namespace RoosterLMS\S1f;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Earlier\AddonApi;
use RoosterLMS\Earlier\ConsentProfile;
use RoosterLMS\Earlier\EarlierService;
use RoosterLMS\Earlier\PrivacyExport;
use RoosterLMS\Earlier\TellForm;
use RoosterLMS\Earlier\Unsubscribe;
use RoosterLMS\Rest\EarlierLearnersController;
use RoosterLMS\Rest\UnsubscribeController;

defined( 'ABSPATH' ) || exit;

final class Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_filter( 'rooster_lms_run_handlers', array( self::class, 'run_handlers' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( PrivacyExport::class, 'add' ) );
		add_filter( 'rooster_lms_earlier_learners_send_now', array( AddonApi::class, 'send_now' ), 10, 6 );
		add_filter( 'rooster_lms_offers_consent_write', array( AddonApi::class, 'consent_write' ), 10, 4 );
		add_filter( 'rooster_lms_seal_secret', array( AddonApi::class, 'seal' ), 10, 2 );
		add_filter( 'rooster_lms_open_secret', array( AddonApi::class, 'open' ), 10, 2 );
		( new Unsubscribe() )->register();
		if ( is_admin() ) {
			add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( new TellForm(), 'add_box' ), 30, 1 );
			( new ConsentProfile() )->register();
		}
	}

	public static function run_handlers( $handlers ) {
		if ( is_array( $handlers ) ) {
			$handlers[] = EarlierService::handler();
		}
		return $handlers;
	}

	public static function routes(): void {
		( new EarlierLearnersController() )->register_routes();
		( new UnsubscribeController() )->register_routes();
	}
}
