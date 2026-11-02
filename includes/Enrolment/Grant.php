<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class Grant {

	public function __construct(
		public readonly int $id,
		public readonly int $org_id,
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly int $sources,
		public readonly string $granted_at,
		public readonly int $granted_by,
		public readonly ?string $revoked_at
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['org_id'],
			(int) $row['user_id'],
			(int) $row['course_id'],
			(int) $row['sources'],
			(string) $row['granted_at'],
			(int) $row['granted_by'],
			null === $row['revoked_at'] ? null : (string) $row['revoked_at']
		);
	}

	public function is_active(): bool {
		return null === $this->revoked_at;
	}

	public function has( GrantSource $source ): bool {
		return ( $this->sources & $source->value ) !== 0;
	}
}
