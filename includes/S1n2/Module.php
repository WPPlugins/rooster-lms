<?php

namespace RoosterLMS\S1n2;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Invitations\AccountInvitations;
use RoosterLMS\Invitations\EarlierBridge;
use RoosterLMS\Invitations\InviteesTable;
use RoosterLMS\Invitations\Panel;
use RoosterLMS\Invitations\Privacy;
use RoosterLMS\Invitations\RsvpRoute;
use RoosterLMS\Invitations\RsvpService;
use RoosterLMS\Invitations\Sender;
use RoosterLMS\Rest\InvitationsController;

defined( 'ABSPATH' ) || exit;

final class Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		( new RsvpRoute() )->register();
		( new \RoosterLMS\Newsletter\NewsletterModule() )->register();
		\RoosterLMS\Invitations\MessagesBridge::register();
		\RoosterLMS\Invitations\Interest::register();
		add_action( Sender::HOOK, array( Sender::class, 'run' ), 10, 2 );
		add_filter( 'rooster_lms_account_sections', array( AccountInvitations::class, 'add' ) );
		add_filter( 'rooster_lms_data_tables', array( self::class, 'tables' ) );
		add_action( 'rooster_lms_earlier_learners_sent', array( EarlierBridge::class, 'on_sent' ), 10, 5 );
		add_action( 'rooster_lms_earlier_learner_notified', array( EarlierBridge::class, 'on_notified' ), 10, 3 );
		add_action( 'rooster_lms_registered', array( RsvpService::class, 'on_registered' ), 10, 4 );
		add_filter( 'rooster_lms_registration_confirm_allowed', array( RsvpService::class, 'allow_confirm' ), 10, 3 );
		add_filter( 'wp_privacy_personal_data_exporters', array( Privacy::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( Privacy::class, 'erasers' ), 9 );
		add_filter( 'rooster_lms_user_data_tables', array( Privacy::class, 'registry' ) );
		add_action( 'deleted_user', array( Privacy::class, 'on_user_gone' ), 10, 1 );
		add_action( 'remove_user_from_blog', array( Privacy::class, 'on_user_gone' ), 10, 1 );
		if ( is_admin() ) {
			add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( new Panel(), 'add_box' ), 31, 1 );
		}
	}

	public static function routes(): void {
		( new InvitationsController() )->register_routes();
	}

	public static function tables( $tables ) {
		if ( is_array( $tables ) ) {
			$tables[ InviteesTable::ID ] = InviteesTable::class;
		}
		return $tables;
	}
}
