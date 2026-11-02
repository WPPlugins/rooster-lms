<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class GradingRow {

	public function __construct(
		public readonly int $attempt_id,
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly int $item_id,
		public readonly int $unit_id,
		public readonly string $submitted_at,
		public readonly int $pending
	) {}
}
