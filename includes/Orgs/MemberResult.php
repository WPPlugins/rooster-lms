<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class MemberResult {

	public function __construct(
		public readonly MemberOutcome $outcome,
		public readonly ?Membership $membership,
		public readonly int $revoked_grants = 0
	) {}

	public function changed(): bool {
		return MemberOutcome::UNCHANGED !== $this->outcome;
	}
}
