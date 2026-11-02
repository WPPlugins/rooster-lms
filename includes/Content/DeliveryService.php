<?php

namespace RoosterLMS\Content;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class DeliveryService {

	public function set( int $course_id, Delivery $delivery, int $venue_id, int $capacity, Actor $actor ): Course {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		if ( $capacity < 0 || $capacity > 1000000 ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'capacity' ) );
		}
		if ( $venue_id < 0 || ( $venue_id > 0 && null === Services::venue_repo()->get( $venue_id ) ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'venue' ) );
		}
		$capacity_changed = false;
		$new_venue        = $venue_id > 0 && $venue_id !== $course->venue_id ? $venue_id : 0;
		Transaction::run(
			static function () use ( $course_id, $delivery, $venue_id, $capacity, $actor, $new_venue, &$capacity_changed ): void {
				if ( $new_venue > 0 && ! \RoosterLMS\Venues\VenueService::hold( $new_venue ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'venue' ) );
				}
				$row = Db::row( 'SELECT delivery, venue_id, capacity FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				if ( (int) $row['delivery'] === $delivery->value && (int) $row['venue_id'] === $venue_id && (int) $row['capacity'] === $capacity ) {
					return;
				}
				$capacity_changed = (int) $row['capacity'] !== $capacity;
				if ( $venue_id > 0 ) {
					Db::query( 'UPDATE %i SET delivery = %d, venue_id = %d, capacity = %d, updated_at = %s WHERE id = %d', Db::table( 'courses' ), $delivery->value, $venue_id, $capacity, Transaction::now(), $course_id );
				} else {
					Db::query( 'UPDATE %i SET delivery = %d, venue_id = NULL, capacity = %d, updated_at = %s WHERE id = %d', Db::table( 'courses' ), $delivery->value, $capacity, Transaction::now(), $course_id );
				}
				( new EventWriter() )->record( new Event( Verb::COURSE_SETTINGS_CHANGED, $actor, 0, $course_id ) );
			}
		);
		Services::course_repo()->forget( array( $course_id ) );
		if ( $capacity_changed ) {
			self::capacity_changed( $course_id );
		}
		return Services::course_repo()->get( $course_id ) ?? $course;
	}

	public function set_attendance_required( int $course_id, bool $required, Actor $actor ): Course {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $course->home_post_id );
		if ( $course->attendance_required === $required ) {
			return $course;
		}
		Transaction::run(
			static function () use ( $course_id, $required, $actor ): void {
			Db::query( 'UPDATE %i SET attendance_required = %d, updated_at = %s WHERE id = %d', Db::table( 'courses' ), $required ? 1 : 0, Transaction::now(), $course_id );
				( new EventWriter() )->record( new Event( Verb::COURSE_SETTINGS_CHANGED, $actor, 0, $course_id ) );
			}
		);
		Services::course_repo()->forget( array( $course_id ) );
		return Services::course_repo()->get( $course_id ) ?? $course;
	}

	public static function capacity_changed( int $course_id ): void {
		$fire = static function () use ( $course_id ): void {
			do_action( 'rooster_lms_course_capacity_changed', $course_id );
		};
		Transaction::after_commit( $fire );
	}
}
