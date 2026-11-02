<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class ImportedGrant {

	public function __construct(
		public readonly int $course_id,
		public readonly int $sources,
		public readonly string $granted_at,
		public readonly ?string $revoked_at = null
	) {}
}
