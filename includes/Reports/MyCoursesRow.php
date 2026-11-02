<?php

namespace RoosterLMS\Reports;

defined( 'ABSPATH' ) || exit;

final class MyCoursesRow {

	public function __construct(
		public readonly int $course_id,
		public readonly int $post_id,
		public readonly string $title,
		public readonly string $url,
		public readonly ?int $thumbnail_id,
		public readonly \RoosterLMS\Enrolment\EnrolmentStatus $enrolment_status,
		public readonly \RoosterLMS\Progress\ProgressStatus $status,
		public readonly int $percent,
		public readonly int $items_done,
		public readonly int $items_total,
		public readonly string $enrolled_at,
		public readonly ?string $completed_at,
		public readonly ?string $last_activity_at,
		public readonly int $prereq_count = 0,
		public readonly ?\RoosterLMS\Progress\ScopedView $scope = null,
		public readonly ?string $ended_at = null
	) {}
}
