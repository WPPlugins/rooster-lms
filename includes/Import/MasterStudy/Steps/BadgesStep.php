<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\CourseInfo\LookupService;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class BadgesStep extends CourseLookupStep {

	public function key(): string {
		return 'badges';
	}

	protected function source_type(): string {
		return 'badge';
	}

	protected function settings_key(): string {
		return 'course_statuses_config';
	}

	protected function meta_key(): string {
		return 'status';
	}

	protected function service(): LookupService {
		return Services::course_badges();
	}

	protected function builtins(): array {
		return array(
			'hot'     => 'Hot',
			'new'     => 'New',
			'special' => 'Special',
		);
	}

	protected function unnamed_check(): string {
		return 'badge_unnamed';
	}
}
