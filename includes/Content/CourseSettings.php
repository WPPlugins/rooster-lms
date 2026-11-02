<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class CourseSettings {

	public function __construct(
		public readonly CourseVisibility $visibility,
		public readonly EnrolPolicy $enrol_policy,
		public readonly CompletionRule $completion_rule,
		public readonly int $completion_percent,
		public readonly ?bool $sequential = null,
		public readonly ?int $certificate_tpl_id = null
	) {}
}
