<?php

namespace RoosterLMS\Points;

use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Awards {

	public static function register(): void {
		add_action( 'rooster_lms_registered', array( self::class, 'registered' ), 20, 1 );
		add_action( 'register_new_user', array( self::class, 'registered' ), 20, 1 );
		add_action( 'rooster_lms_enrolled', array( self::class, 'enrolled' ), 20, 3 );
		add_action( 'rooster_lms_item_completed', array( self::class, 'item_completed' ), 20, 2 );
		add_action( 'rooster_lms_attempt_graded', array( self::class, 'attempt_graded' ), 20, 5 );
		add_action( 'rooster_lms_regrade_applied', array( self::class, 'regrade_applied' ), 20, 3 );
		add_action( 'rooster_lms_course_completed', array( self::class, 'course_completed' ), 20, 2 );
		add_action( 'rooster_lms_certificate_issued', array( self::class, 'certificate_issued' ), 20, 3 );
		add_action( 'rooster_lms_attendance_certificate_issued', array( self::class, 'attendance_certificate_issued' ), 20, 2 );
		add_action( 'rooster_lms_cohort_membership_changed', array( self::class, 'cohort_changed' ), 20, 3 );
	}

	private static function on(): bool {
		return (bool) Settings::get( 'points_enabled' );
	}

	public static function registered( $user_id ): void {
		if ( self::on() ) {
			Services::points()->award( (int) $user_id, PointsEvent::REGISTERED, PointsObject::USER, (int) $user_id );
		}
	}

	public static function enrolled( $enrolment_id, $user_id, $course_id ): void {
		unset( $enrolment_id );
		if ( self::on() ) {
			Services::points()->award( (int) $user_id, PointsEvent::COURSE_ENROLLED, PointsObject::COURSE, (int) $course_id );
		}
	}

	public static function item_completed( $user_id, $item_id ): void {
		if ( ! self::on() ) {
			return;
		}
		$unit = self::unit_of( (int) $item_id );
		if ( null === $unit ) {
			return;
		}
		$event = match ( $unit['type'] ) {
			UnitType::LESSON->value     => PointsEvent::LESSON_PASSED,
			UnitType::ASSIGNMENT->value => PointsEvent::ASSIGNMENT_PASSED,
			default                     => null,
		};
		if ( null !== $event ) {
			Services::points()->award( (int) $user_id, $event, PointsObject::UNIT, $unit['id'] );
		}
	}

	public static function attempt_graded( $attempt_id, $user_id, $item_id, $result, $score_pct ): void {
		unset( $attempt_id );
		if ( 'passed' !== $result || ! self::on() ) {
			return;
		}
		$unit = self::unit_of( (int) $item_id );
		if ( null === $unit ) {
			return;
		}
		Services::points()->award( (int) $user_id, PointsEvent::QUIZ_PASSED, PointsObject::UNIT, $unit['id'] );
		if ( null !== $score_pct && (float) $score_pct >= 100.0 ) {
			Services::points()->award( (int) $user_id, PointsEvent::PERFECT_QUIZ, PointsObject::UNIT, $unit['id'] );
		}
	}

	public static function regrade_applied( $run_id, $unit_id, $changed ): void {
		unset( $changed );
		if ( ! self::on() ) {
			return;
		}
		$run     = Services::runs()->get( (int) $run_id );
		$preview = null === $run ? 0 : $run->parent_id;
		$unit    = (int) $unit_id;
		if ( $preview <= 0 || $unit <= 0 ) {
			return;
		}
		foreach ( array_map( 'intval', Db::col( 'SELECT DISTINCT user_id FROM %i WHERE run_id = %d AND applied_at IS NOT NULL', Db::table( 'regrades' ), $preview ) ) as $user ) {
			$best = Db::row( 'SELECT MAX(result = %d) AS passed, MAX(result = %d AND score_pct >= 100) AS perfect FROM %i WHERE unit_id = %d AND user_id = %d AND status IN (%d, %d)', QuizResult::PASSED->value, QuizResult::PASSED->value, Db::table( 'attempts' ), $unit, $user, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value );
			Services::points()->settle( $user, PointsEvent::QUIZ_PASSED, PointsObject::UNIT, $unit, ! empty( $best['passed'] ) );
			Services::points()->settle( $user, PointsEvent::PERFECT_QUIZ, PointsObject::UNIT, $unit, ! empty( $best['perfect'] ) );
		}
	}

	public static function course_completed( $user_id, $course_id ): void {
		if ( self::on() ) {
			Services::points()->award( (int) $user_id, PointsEvent::COURSE_COMPLETED, PointsObject::COURSE, (int) $course_id );
		}
	}

	public static function certificate_issued( $certificate_id, $user_id, $course_id = 0 ): void {
		if ( self::on() ) {
			Services::points()->award( (int) $user_id, PointsEvent::CERTIFICATE_ISSUED, PointsObject::CERTIFICATE, (int) $certificate_id, CoursePoints::points( (int) $course_id, PointsEvent::CERTIFICATE_ISSUED ) );
		}
	}

	public static function attendance_certificate_issued( $certificate_id, $user_id ): void {
		if ( ! self::on() || null === CoursePoints::site( PointsEvent::ATTENDANCE_CERTIFICATE ) ) {
			return;
		}
		$course = (int) Db::value( 'SELECT course_id FROM %i WHERE id = %d', Db::table( 'certificates' ), (int) $certificate_id );
		Services::points()->award( (int) $user_id, PointsEvent::ATTENDANCE_CERTIFICATE, PointsObject::CERTIFICATE, (int) $certificate_id, CoursePoints::points( $course, PointsEvent::ATTENDANCE_CERTIFICATE ) );
	}

	public static function cohort_changed( $cohort_id, $user_ids, $joined ): void {
		if ( true !== (bool) $joined || ! is_array( $user_ids ) || ! self::on() || 0 === Services::points_repo()->points_for( PointsEvent::GROUP_JOINED ) ) {
			return;
		}
		foreach ( $user_ids as $user_id ) {
			Services::points()->award( (int) $user_id, PointsEvent::GROUP_JOINED, PointsObject::COHORT, (int) $cohort_id );
		}
	}

	private static function unit_of( int $item_id ): ?array {
		if ( $item_id <= 0 ) {
			return null;
		}
		$row = Db::row( 'SELECT u.id, u.unit_type FROM %i i JOIN %i u ON u.id = i.unit_id WHERE i.id = %d', Db::table( 'items' ), Db::table( 'units' ), $item_id );
		return null === $row ? null : array(
			'id'   => (int) $row['id'],
			'type' => (int) $row['unit_type'],
		);
	}
}
