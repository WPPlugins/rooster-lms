<?php

namespace RoosterLMS\Reports;

defined( 'ABSPATH' ) || exit;

final class ReportRow {

	public function __construct(
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly string $display_name,
		public readonly string $email,
		public readonly string $course_title,
		public readonly string $course_url,
		public readonly \RoosterLMS\Progress\ProgressStatus $status,
		public readonly int $percent,
		public readonly ?int $items_done,
		public readonly ?int $items_total,
		public readonly string $granted_at,
		public readonly string $enrolled_at,
		public readonly ?string $started_at,
		public readonly ?string $completed_at,
		public readonly ?string $last_activity_at,
		public readonly int $job_role_id = 0,
		public readonly int $location_id = 0,
		public readonly string $staff_status = '',
		public readonly array $extra = array(),
		public readonly bool $assigned = true,
		public readonly ?\RoosterLMS\Progress\ScopedView $scope = null,
		public readonly ?array $units = null,
		public readonly bool $former = false
	) {}

	public function unit_id(): int {
		return $this->location_id;
	}

	public function with_extra( array $extra ): self {
		return new self(
			$this->user_id,
			$this->course_id,
			$this->display_name,
			$this->email,
			$this->course_title,
			$this->course_url,
			$this->status,
			$this->percent,
			$this->items_done,
			$this->items_total,
			$this->granted_at,
			$this->enrolled_at,
			$this->started_at,
			$this->completed_at,
			$this->last_activity_at,
			$this->job_role_id,
			$this->location_id,
			$this->staff_status,
			$extra,
			$this->assigned,
			$this->scope,
			$this->units
		);
	}
}
