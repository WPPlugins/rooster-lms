<?php

namespace RoosterLMS\Plans;

defined( 'ABSPATH' ) || exit;

final class PlanAssignment {

	public function __construct(
		public readonly int $id,
		public readonly int $plan_id,
		public readonly int $org_id,
		public readonly int $user_id,
		public readonly AssignmentStatus $status,
		public readonly ?int $seats,
		public readonly AssignmentSource $source,
		public readonly string $source_ref,
		public readonly string $starts_at,
		public readonly ?string $ends_at,
		public readonly ?string $grace_ends_at,
		public readonly int $reminded,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['plan_id'],
			(int) $r['org_id'],
			(int) $r['user_id'],
			AssignmentStatus::tryFrom( (int) $r['status'] ) ?? AssignmentStatus::CANCELLED,
			null === $r['seats'] ? null : (int) $r['seats'],
			AssignmentSource::tryFrom( (int) $r['source'] ) ?? AssignmentSource::MANUAL,
			(string) $r['source_ref'],
			(string) $r['starts_at'],
			null === $r['ends_at'] ? null : (string) $r['ends_at'],
			null === $r['grace_ends_at'] ? null : (string) $r['grace_ends_at'],
			(int) $r['reminded'],
			(int) $r['created_by'],
			(string) $r['created_at'],
			(string) $r['updated_at']
		);
	}

	public function is_open(): bool {
		return in_array( $this->status, array( AssignmentStatus::PENDING, AssignmentStatus::ACTIVE, AssignmentStatus::GRACE ), true );
	}

	public function grants_access(): bool {
		return AssignmentStatus::ACTIVE === $this->status || AssignmentStatus::GRACE === $this->status;
	}
}
