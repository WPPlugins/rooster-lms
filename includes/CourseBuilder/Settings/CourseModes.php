<?php

namespace RoosterLMS\CourseBuilder\Settings;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\MeetingLinks;

defined( 'ABSPATH' ) || exit;

final class CourseModes {

	public const QA_MAX = 5;

	public const PRIVATE_MAX = 2;

	public const REVIEWS_MAX = 2;

	public static function set( int $course_id, ?int $qa, ?int $reviews, Actor $actor ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		if ( ( null !== $qa && ( $qa < 0 || $qa > self::QA_MAX ) ) || ( null !== $reviews && ( $reviews < 0 || $reviews > self::REVIEWS_MAX ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'mode' ) );
		}
		$set = array();
		if ( null !== $qa && $qa !== $course->qa_mode ) {
			$set['qa_mode'] = $qa;
		}
		if ( null !== $reviews && $reviews !== $course->reviews_mode ) {
			$set['reviews_mode'] = $reviews;
		}
		return self::write( $course_id, $set );
	}

	public static function set_meeting_links( int $course_id, int $rule, Actor $actor ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		if ( $rule < 0 || $rule > MeetingLinks::MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'mode' ) );
		}
		return self::write( $course_id, $rule === $course->meeting_links ? array() : array( 'meeting_links' => $rule ) );
	}

	public static function set_qa_private( int $course_id, int $rule, Actor $actor ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		if ( $rule < 0 || $rule > self::PRIVATE_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'mode' ) );
		}
		return self::write( $course_id, $rule === $course->qa_private ? array() : array( 'qa_private' => $rule ) );
	}

	private static function write( int $course_id, array $set ): bool {
		if ( array() === $set ) {
			return false;
		}
		Transaction::run(
			static function () use ( $course_id, $set ): void {
			foreach ( $set as $column => $value ) {
					Db::query( 'UPDATE %i SET %i = %d, updated_at = %s WHERE id = %d', Db::table( 'courses' ), $column, $value, Transaction::now(), $course_id );
				}
			}
		);
		Services::course_repo()->forget( array( $course_id ) );
		\RoosterLMS\Community\CourseFacts::forget();
		MeetingLinks::reset();
		do_action( 'rooster_lms_course_details_changed', $course_id, array_keys( $set ) );
		return true;
	}
}
