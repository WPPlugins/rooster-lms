<?php

namespace RoosterLMS\S1c;

use RoosterLMS\Live\Lesson\AttendancePage;
use RoosterLMS\Live\Lesson\AttendanceRules;
use RoosterLMS\Live\Lesson\FrontRoutes;
use RoosterLMS\Live\Lesson\LessonModule;
use RoosterLMS\Live\Lesson\LessonState;
use RoosterLMS\Live\Lesson\ProtectedHealth;
use RoosterLMS\Live\Lesson\ProviderFields;
use RoosterLMS\Live\Notices\LiveNotices;
use RoosterLMS\Rest\LiveLessonController;

defined( 'ABSPATH' ) || exit;

final class Module {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		( new LessonModule() )->register();
		( new FrontRoutes() )->register();
		( new AttendanceRules() )->register();
		( new AttendancePage() )->register();
		( new LiveNotices() )->register();
		( new ProtectedHealth() )->register();
		( new ProviderFields() )->register();
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'rooster_lms_live_phase_changed', array( LessonState::class, 'phase_changed' ), 10, 1 );
		add_action( 'rooster_lms_materials_changed', array( LessonState::class, 'materials_changed' ), 10, 1 );
	}

	public static function routes(): void {
		( new LiveLessonController() )->register_routes();
	}
}
