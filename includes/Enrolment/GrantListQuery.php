<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class GrantListQuery {

	public function __construct(
		public readonly int $user_id = 0,
		public readonly int $course_id = 0,
		public readonly int $page = 1,
		public readonly int $per_page = 50
	) {}
}
