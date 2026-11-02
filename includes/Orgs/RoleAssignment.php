<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class RoleAssignment {

	public const ROLES = 14;

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly int $user_id,
		public readonly int $unit_id,
		public readonly int $roles,
		public readonly bool $open,
		public readonly ?string $starts_on,
		public readonly ?string $ends_on,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly ?int $revoked_by = null,
		public readonly ?string $revoked_at = null
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['org_id'],
			(int) $row['user_id'],
			(int) $row['unit_id'],
			(int) $row['roles'],
			isset( $row['open_slot'] ),
			isset( $row['starts_on'] ) && '' !== (string) $row['starts_on'] ? (string) $row['starts_on'] : null,
			isset( $row['ends_on'] ) && '' !== (string) $row['ends_on'] ? (string) $row['ends_on'] : null,
			(int) ( $row['created_by'] ?? 0 ),
			(string) ( $row['created_at'] ?? '' ),
			isset( $row['revoked_by'] ) ? (int) $row['revoked_by'] : null,
			isset( $row['revoked_at'] ) ? (string) $row['revoked_at'] : null
		);
	}

	public function in_force( string $today ): bool {
		return $this->open && InForce::holds( $this->starts_on, $this->ends_on, $today );
	}

	public function has( MemberRole $role ): bool {
		return ( $this->roles & $role->value ) === $role->value;
	}

	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'org_id'     => $this->org_id,
			'user_id'    => $this->user_id,
			'unit_id'    => $this->unit_id,
			'roles'      => array_map( static fn( MemberRole $r ): string => strtolower( $r->name ), MemberRole::from_mask( $this->roles ) ),
			'open'       => $this->open,
			'starts_on'  => $this->starts_on,
			'ends_on'    => $this->ends_on,
			'created_at' => $this->created_at,
			'revoked_at' => $this->revoked_at,
		);
	}
}
