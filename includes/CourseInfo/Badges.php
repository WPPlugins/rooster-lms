<?php

namespace RoosterLMS\CourseInfo;

use RoosterLMS\I18n\TextObject;
use RoosterLMS\Import\ImportObject;

defined( 'ABSPATH' ) || exit;

final class Badges extends LookupService {

	protected function table(): string {
		return 'course_badges';
	}

	protected function column(): string {
		return 'badge_id';
	}

	public function text_object(): TextObject {
		return TextObject::BADGE;
	}

	public function import_object(): ImportObject {
		return ImportObject::BADGE;
	}

	protected function label_max(): int {
		return 60;
	}

	protected function has_style(): bool {
		return true;
	}

	public function builtin_labels(): array {
		return array(
			'hot'     => _x( 'Hot', 'course badge', 'rooster-lms' ),
			'new'     => _x( 'New', 'course badge', 'rooster-lms' ),
			'special' => _x( 'Special', 'course badge', 'rooster-lms' ),
		);
	}
}
