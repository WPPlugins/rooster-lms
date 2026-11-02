<?php

namespace RoosterLMS\CourseInfo;

use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportObject;

defined( 'ABSPATH' ) || exit;

final class Levels extends LookupService {

	protected function table(): string {
		return 'course_levels';
	}

	protected function column(): string {
		return 'level_id';
	}

	public function text_object(): TextObject {
		return TextObject::LEVEL;
	}

	public function import_object(): ImportObject {
		return ImportObject::LEVEL;
	}

	protected function label_max(): int {
		return 100;
	}

	public function builtin_labels(): array {
		return array(
			'beginner'     => _x( 'Beginner', 'course level', 'rooster-lms' ),
			'intermediate' => _x( 'Intermediate', 'course level', 'rooster-lms' ),
			'advanced'     => _x( 'Advanced', 'course level', 'rooster-lms' ),
		);
	}
}
