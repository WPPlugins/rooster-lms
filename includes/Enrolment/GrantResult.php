<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class GrantResult {

	public function __construct(
		public readonly GrantOutcome $outcome,
		public readonly int $grant_id,
		public readonly int $sources,
		public readonly ?Enrolment $enrolment,
		public readonly bool $enrolment_changed,
		public readonly int $added = 0
	) {}

	public function changed(): bool {
		return GrantOutcome::UNCHANGED !== $this->outcome;
	}
}
