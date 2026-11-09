<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class RequestsModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		\RoosterLMS\Blocks\Render\EnrolRequestForm::register();
		\RoosterLMS\Blocks\Tables\AccountEnrolRequestsTable::register();
		\RoosterLMS\Messages\EnrolRequestNotice::register();
		add_action( 'rooster_lms_course_state_changed', array( EnrolRequests::class, 'course_state_changed' ), 30, 3 );
	}
}
