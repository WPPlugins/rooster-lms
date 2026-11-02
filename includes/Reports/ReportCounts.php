<?php

namespace RoosterLMS\Reports;

defined( 'ABSPATH' ) || exit;

final class ReportCounts {

	public function __construct(
		public readonly int $assigned,
		public readonly int $not_started,
		public readonly int $in_progress,
		public readonly int $completed
	) {}
}
