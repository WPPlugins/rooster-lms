<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class CatalogueRow {

	public function __construct(
		public readonly int $course_id,
		public readonly int $post_id,
		public readonly string $title,
		public readonly string $url,
		public readonly string $excerpt,
		public readonly ?int $thumbnail_id,
		public readonly ?\RoosterLMS\Enrolment\EnrolmentStatus $enrolment_status,
		public readonly ?\RoosterLMS\Progress\ProgressStatus $progress_status,
		public readonly int $percent,
		public readonly ?int $learners = null,
		public readonly int $prereq_count = 0,
		public readonly int $level_id = 0,
		public readonly bool $is_featured = false,
		public readonly ?array $badge = null,
		public readonly ?float $rating_avg = null,
		public readonly int $rating_count = 0,
		public readonly ?bool $saved = null,
		public readonly string $category = '',
		public readonly string $duration = '',
		public readonly int $lessons = 0,
		public readonly bool $upcoming = false,
		public readonly int $enrol_policy = 0,
		public readonly int $offer_product = 0,
		public readonly int $author_id = 0,
		public readonly bool $archived = false,
		public readonly string $code = ''
	) {}
}
