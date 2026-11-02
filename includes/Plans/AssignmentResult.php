<?php

namespace RoosterLMS\Plans;

use RoosterLMS\Enrolment\ChangeResult;

defined( 'ABSPATH' ) || exit;

final class AssignmentResult {

	public function __construct(
		public readonly ?PlanAssignment $assignment,
		public readonly ChangeResult $change,
		public readonly ?array $preview = null
	) {}

	public function needs_confirmation(): bool {
		return null === $this->assignment && null === $this->preview && $this->change->needs_confirmation;
	}

	public function is_preview(): bool {
		return null !== $this->preview;
	}
}
