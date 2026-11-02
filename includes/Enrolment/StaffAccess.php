<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class StaffAccess {

	public static function notice_text(): string {
		return __( 'You are viewing this course as staff: your progress is not reported to any organisation.', 'rooster-lms' );
	}

	public static function ensure( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 || $course_id <= 0 ) {
			return false;
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null !== $enrolment && $enrolment->is_active() ) {
			return true;
		}
		if ( null === Services::gate()->staff_access( $user_id, $course_id ) ) {
			return false;
		}
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || ! $course->is_active() ) {
			return false;
		}
		try {
			$result = Services::grants()->grant( 0, $user_id, $course_id, GrantSource::STAFF, Actor::staff( $user_id ) );
		} catch ( DomainError $e ) {
			return false;
		}
		return null !== $result->enrolment && $result->enrolment->is_active();
	}

	public static function ensure_for_item( int $user_id, int $item_id ): bool {
		if ( $user_id <= 0 || $item_id <= 0 ) {
			return false;
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		return null !== $item && self::ensure( $user_id, $item->course_id );
	}

	public static function would_enrol( int $user_id, int $item_id ): bool {
		if ( $user_id <= 0 || $item_id <= 0 ) {
			return false;
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item || null === Services::gate()->staff_access( $user_id, $item->course_id ) ) {
			return false;
		}
		$course = Services::course_repo()->get( $item->course_id );
		if ( null === $course || ! $course->is_active() ) {
			return false;
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $item->course_id ) )[ $item->course_id ] ?? null;
		return null === $enrolment || ! $enrolment->is_active();
	}

	public static function viewing_as_staff( int $user_id, int $course_id ): bool {
		if ( $user_id <= 0 || $course_id <= 0 || null === Services::gate()->staff_access( $user_id, $course_id ) ) {
			return false;
		}
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null === $enrolment || ! $enrolment->is_active() ) {
			return true;
		}
		$mask = 0;
		foreach ( Services::grant_repo()->active_for( $user_id, $course_id ) as $grant ) {
			$mask |= $grant->sources;
		}
		return ! GrantSource::counts( $mask );
	}

	public static function notice( int $user_id, int $course_id ): string {
		if ( ! self::viewing_as_staff( $user_id, $course_id ) ) {
			return '';
		}
		return '<p class="rooster-lms-notice rooster-lms-notice--info rooster-lms-staff-notice" role="note">' . esc_html( self::notice_text() ) . '</p>';
	}
}
