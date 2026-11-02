<?php

namespace RoosterLMS\Reports;

defined( 'ABSPATH' ) || exit;

final class MyCoursesQuery {

	public function __construct(
		public readonly ?\RoosterLMS\Progress\ProgressStatus $status = null,
		public readonly int $page = 1,
		public readonly int $per_page = 50,
		public readonly string $lang = ''
	) {}
}
