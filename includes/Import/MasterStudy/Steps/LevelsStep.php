<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\CourseInfo\LookupService;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class LevelsStep extends CourseLookupStep {

	public function key(): string {
		return 'levels';
	}

	protected function source_type(): string {
		return 'level';
	}

	protected function settings_key(): string {
		return 'course_levels_config';
	}

	protected function meta_key(): string {
		return 'level';
	}

	protected function service(): LookupService {
		return Services::course_levels();
	}

	protected function builtins(): array {
		return array(
			'beginner'     => 'Beginner',
			'intermediate' => 'Intermediate',
			'advanced'     => 'Advanced',
		);
	}

	protected function unnamed_check(): string {
		return 'level_unnamed';
	}
}
