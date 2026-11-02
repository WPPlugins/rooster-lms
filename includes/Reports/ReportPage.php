<?php

namespace RoosterLMS\Reports;

defined( 'ABSPATH' ) || exit;

final class ReportPage {

	public function __construct(
		public readonly array $rows,
		public readonly int $total,
		public readonly int $pages,
		public readonly ReportCounts $counts,
		public readonly string $orderby = 'name',
		public readonly bool $course_sorts_only = false
	) {}
}
