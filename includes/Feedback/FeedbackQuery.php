<?php

namespace RoosterLMS\Feedback;

defined( 'ABSPATH' ) || exit;

final class FeedbackQuery {

	public function __construct(
		public readonly int $org_id,
		public readonly int $course_id,
		public readonly int $section_id = -1,
		public readonly int $form_id = 0,
		public readonly int $cohort_id = 0,
		public readonly ?string $from = null,
		public readonly ?string $to = null,
		public readonly int $category_id = 0
	) {}
}
