<?php

namespace RoosterLMS\Certificates;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CertificateIssuer {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rooster_lms_course_completed', array( $this, 'on_completed' ), 10, 3 );
	}

	public function on_completed( $user_id, $course_id = 0, $cycle = 1 ): void {
		try {
			Services::certificates()->issue( (int) $user_id, (int) $course_id, (int) $cycle, Actor::system() );
		} catch ( \RoosterLMS\Domain\DomainError | \RoosterLMS\Data\DbError $e ) {
			unset( $e );
		}
	}
}
