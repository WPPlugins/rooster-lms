<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class BulkPreview {

	public function __construct(
		public readonly int $learners,
		public readonly int $courses,
		public readonly int $pairs,
		public readonly int $changes,
		public readonly int $unchanged,
		public readonly int $excluded_catalogue,
		public readonly int $excluded_protected,
		public readonly int $programme_sourced,
		public readonly string $token
	) {}

	public function to_array(): array {
		return get_object_vars( $this );
	}
}
