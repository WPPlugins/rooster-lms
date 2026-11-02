<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class OfferingEnrolment {

	public const ACTIVE = 1;

	public const WITHDRAWN = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $offering_id,
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly int $cycle,
		public readonly int $status,
		public readonly string $joined_at,
		public readonly ?string $left_at = null,
		public readonly int $added_by = 0,
		public readonly int $run_id = 0
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['offering_id'],
			(int) $r['user_id'],
			(int) $r['course_id'],
			(int) $r['cycle'],
			(int) $r['status'],
			(string) $r['joined_at'],
			isset( $r['left_at'] ) ? (string) $r['left_at'] : null,
			(int) ( $r['added_by'] ?? 0 ),
			(int) ( $r['run_id'] ?? 0 )
		);
	}

	public function is_active(): bool {
		return self::ACTIVE === $this->status;
	}

	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'offering_id' => $this->offering_id,
			'user_id'     => $this->user_id,
			'course_id'   => $this->course_id,
			'cycle'       => $this->cycle,
			'status'      => self::ACTIVE === $this->status ? 'active' : 'withdrawn',
			'joined_at'   => $this->joined_at,
			'left_at'     => $this->left_at,
			'run_id'      => $this->run_id,
		);
	}
}
