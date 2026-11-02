<?php

namespace RoosterLMS\Enrolment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Capacity {

	public function remaining( int $course_id ): ?int {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || $course->capacity <= 0 ) {
			return null;
		}
		return max( 0, $course->capacity - $this->learners( $course_id, false ) );
	}

	public function remaining_many( array $course_ids ): array {
		$out     = array();
		$limited = array();
		foreach ( Services::course_repo()->get_many( $course_ids ) as $course ) {
			$out[ $course->id ] = null;
			if ( $course->capacity > 0 ) {
				$limited[ $course->id ] = $course->capacity;
			}
		}
		if ( array() === $limited ) {
			return $out;
		}
		$taken = array();
		foreach ( Db::rows( 'SELECT course_id, learners FROM %i WHERE course_id IN (' . implode( ',', array_fill( 0, count( $limited ), '%d' ) ) . ')', array_merge( array( Db::table( 'course_stats' ) ), array_keys( $limited ) ) ) as $row ) {
			$taken[ (int) $row['course_id'] ] = (int) $row['learners'];
		}
		foreach ( $limited as $id => $capacity ) {
			$out[ $id ] = max( 0, $capacity - ( $taken[ $id ] ?? 0 ) );
		}
		return $out;
	}

	public function has_place_locked( int $course_id, int $user_id ): bool {
		$course = Services::course_repo()->get( $course_id );
		if ( null === $course || $course->capacity <= 0 ) {
			return true;
		}
		$capacity = (int) Db::value( 'SELECT capacity FROM %i WHERE id = %d FOR UPDATE', Db::table( 'courses' ), $course_id );
		if ( $capacity <= 0 ) {
			return true;
		}
		$enrolled = Db::value( 'SELECT status FROM %i WHERE user_id = %d AND course_id = %d LOCK IN SHARE MODE', Db::table( 'enrolments' ), $user_id, $course_id );
		if ( null !== $enrolled && EnrolmentStatus::ACTIVE->value === (int) $enrolled ) {
			return true;
		}
		return $this->learners( $course_id, true ) < $capacity;
	}

	public function assert_place_locked( int $course_id, int $user_id ): void {
		if ( ! $this->has_place_locked( $course_id, $user_id ) ) {
			DomainError::raise( ErrorCode::FULL, array( 'reason' => 'capacity' ) );
		}
	}

	private function learners( int $course_id, bool $locked ): int {
		global $wpdb;
		$sql = SqlPart::of( 'SELECT learners FROM %i WHERE course_id = %d', Db::table( 'course_stats' ), $course_id );
		return (int) Db::value( $locked ? $sql->add( ' LOCK IN SHARE MODE' ) : $sql );
	}
}
