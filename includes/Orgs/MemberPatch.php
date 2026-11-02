<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class MemberPatch {

	public const JOB_ROLE     = 1;
	public const LOCATION     = 2;
	public const STATUS       = 4;
	public const ACTIVE_UNTIL = 8;

	public function __construct(
		public readonly ?int $job_role_id = null,
		public readonly ?int $location_id = null,
		public readonly ?MemberStatus $status = null,
		public readonly ?string $active_until = null
	) {}

	public function is_empty(): bool {
		return null === $this->job_role_id && null === $this->location_id && null === $this->status && null === $this->active_until;
	}
}
