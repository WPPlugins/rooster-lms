<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class MemberRow {

	public readonly int $job_role_id;

	public readonly int $location_id;

	public readonly ?string $active_until;

	public readonly array $units;

	public function __construct(
		public readonly Membership $membership,
		public readonly string $display_name,
		public readonly string $email,
		public readonly string $staff_status = 'active',
		?array $units = null,
		public readonly bool $units_covered = true,
		public readonly array $fields = array(),
		public readonly array $parked = array(),
		public readonly ?bool $incomplete = null
	) {
		$this->job_role_id  = $membership->job_role_id;
		$this->location_id  = $membership->location_id;
		$this->active_until = $membership->active_until;
		$this->units        = $units ?? ( $membership->location_id > 0
			? array(
				array(
					'id'      => $membership->location_id,
					'primary' => true,
				),
			)
			: array() );
	}
}
