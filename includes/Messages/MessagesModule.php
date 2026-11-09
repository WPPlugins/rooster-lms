<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Core\Settings;
use RoosterLMS\Jobs\Runs;
use RoosterLMS\Rest\NotificationCentreController;
use RoosterLMS\Rest\RemindersController;

defined( 'ABSPATH' ) || exit;

final class MessagesModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		Events::register();
		EventDispatcher::register();
		GradingNotice::register();
		QuizReportNotice::register();
		Actions::register();
		\RoosterLMS\Commerce\SaleNotices::register();
		( new Tracking() )->register();
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'rooster_lms_live_session_rescheduled', array( ReminderScheduler::class, 'rescheduled' ), 20, 6 );
		add_action( 'rooster_lms_live_session_changed', array( ReminderScheduler::class, 'session_changed' ), 25, 2 );
		add_action( 'rooster_lms_message_template_changed', array( ReminderScheduler::class, 'template_changed' ), 10, 2 );
		add_action( ReminderScheduler::REARM, array( ReminderScheduler::class, 'rearm' ), 10, 1 );
		add_action( Sender::DEFERRED, array( Sender::class, 'run_deferred' ), 10, 4 );
		add_action( 'rooster_lms_user_purging', array( ErasedQueue::class, 'on_purging' ), 10, 2 );
		add_action( 'rooster_lms_user_purged', array( ErasedQueue::class, 'on_purged' ), 10, 3 );
		add_action( 'update_option_' . Settings::OPTION, array( Seeder::class, 'mirror_settings' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( Seeder::class, 'mirror_added' ), 10, 2 );
		add_filter( 'rooster_lms_live_trainer_panels', array( RemindersView::class, 'trainer_panel' ), 10, 2 );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( self::class, 'maybe_seed' ) );
			add_action( 'admin_enqueue_scripts', array( CentreView::class, 'enqueue' ) );
			add_action( 'admin_enqueue_scripts', array( RemindersView::class, 'admin_enqueue' ) );
			add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( RemindersView::class, 'add_box' ), 30, 1 );
		}
	}

	public static function routes(): void {
		( new NotificationCentreController() )->register_routes();
		( new RemindersController() )->register_routes();
	}

	public static function maybe_seed(): void {
		if ( Seeder::VERSION !== (int) get_option( Seeder::OPTION, 0 ) && \RoosterLMS\Core\Migrator::installed_version() >= 17 ) {
			Seeder::seed();
		}
	}

	public static function erasers( $erasers ) {
		if ( is_array( $erasers ) ) {
			$erasers['rooster-lms-message-log'] = array(
				'eraser_friendly_name' => __( 'Rooster LMS notification log', 'rooster-lms' ),
				'callback'             => array( self::class, 'erase' ),
			);
		}
		return $erasers;
	}

	public static function erase( $email, $page = 1 ): array {
		unset( $page );
		$email = sanitize_email( (string) $email );
		$n     = '' === $email ? 0 : MessageLog::erase( 0, $email );
		return array(
			'items_removed'  => $n > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	public static function reset(): void {
		TemplateRepository::reset();
		Scope::reset();
		Recipients::reset();
		Renderer::reset();
		Catalog::forget();
		Placeholders::forget();
		ErasedQueue::reset();
	}

	public static function uninstall(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( EventDispatcher::SEND, Sender::DEFERRED, ReminderScheduler::REARM ) as $hook ) {
				as_unschedule_all_actions( $hook, null, Runs::GROUP );
			}
		}
	}
}
