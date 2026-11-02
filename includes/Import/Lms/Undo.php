<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Import\MasterStudy\Steps\CoursesStep;

defined( 'ABSPATH' ) || exit;

final class Undo {

	public static function delete_courses( array $course_ids ): array {
		$entries = array_map(
			static fn( int $id ): object => (object) array( 'object_id' => $id ),
			RawReader::ids( $course_ids )
		);
		return CoursesStep::delete_courses( $entries );
	}

	public static function delete_quizzes( array $unit_ids ): void {
		\RoosterLMS\Import\MasterStudy\Steps\QuizzesStep::delete_quizzes( $unit_ids );
	}

	public static function delete_units( array $unit_ids ): void {
		\RoosterLMS\Import\MasterStudy\Steps\LessonsStep::delete_units( $unit_ids );
	}
}
