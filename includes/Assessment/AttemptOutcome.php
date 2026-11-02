<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class AttemptOutcome {

	public function __construct(
		public readonly Attempt $attempt,
		public readonly bool $replayed,
		public readonly bool $item_completed_now,
		public readonly bool $course_completed_now,
		public readonly int $attempts_left
	) {}
}
