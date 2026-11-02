<?php

namespace RoosterLMS\Reports;

defined( 'ABSPATH' ) || exit;

final class MyCoursesPage {

	public function __construct(
		public readonly array $rows,
		public readonly int $total,
		public readonly int $pages
	) {}
}
