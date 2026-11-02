<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class Membership {

	public function __construct(
		public readonly int $org_id,
		public readonly int $user_id,
		public readonly int $roles,
		public readonly MemberStatus $status,
		public readonly string $joined_at,
		public readonly ?string $left_at,
		public readonly int $added_by,
		public readonly ?string $active_until = null,
		public readonly int $location_id = 0,
		public readonly int $job_role_id = 0
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['org_id'],
			(int) $row['user_id'],
			(int) $row['roles'],
			MemberStatus::tryFrom( (int) $row['status'] ) ?? MemberStatus::ACTIVE,
			(string) $row['joined_at'],
			null === $row['left_at'] ? null : (string) $row['left_at'],
			(int) $row['added_by'],
			isset( $row['active_until'] ) && '' !== (string) $row['active_until'] ? (string) $row['active_until'] : null,
			(int) ( $row['location_id'] ?? 0 ),
			(int) ( $row['job_role_id'] ?? 0 )
		);
	}

	public function has( MemberRole $role ): bool {
		return ( $this->roles & $role->value ) !== 0;
	}

	public function is_current(): bool {
		return null === $this->left_at;
	}
}
