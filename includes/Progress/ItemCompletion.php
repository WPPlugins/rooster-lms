<?php

namespace RoosterLMS\Progress;

defined( 'ABSPATH' ) || exit;

final class ItemCompletion {

	public function __construct(
		public readonly bool $changed,
		public readonly int $item_id,
		public readonly int $course_id,
		public readonly ProgressSnapshot $progress,
		public readonly bool $course_completed_now
	) {}
}
