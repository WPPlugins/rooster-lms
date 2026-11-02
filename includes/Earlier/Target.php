<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Content\Course;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Target {

	public function __construct(
		public readonly Course $course,
		public readonly int $unit_id = 0,
		public readonly int $item_id = 0,
		public readonly int $section_id = 0
	) {}

	public function course_id(): int {
		return $this->course->id;
	}

	public function is_lesson(): bool {
		return $this->unit_id > 0;
	}

	public static function of( int $course_id, int $unit_id = 0 ): self {
		$course = $course_id > 0 ? Services::course_repo()->get( $course_id ) : null;
		if ( null === $course ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( $unit_id <= 0 ) {
			return new self( $course );
		}
		foreach ( Services::curriculum_repo()->placements_for_units( array( $unit_id ) )[ $unit_id ] ?? array() as $item ) {
			if ( $item->course_id === $course->id ) {
				return new self( $course, $unit_id, (int) $item->id, (int) $item->section_id );
			}
		}
		DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unit' ) );
	}
}
