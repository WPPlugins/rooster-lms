<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

final class Enrolment {

	public function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly int $course_id,
		public readonly EnrolmentStatus $status,
		public readonly int $cycle,
		public readonly string $enrolled_at,
		public readonly ?string $access_until,
		public readonly ?string $ended_at
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['user_id'],
			(int) $row['course_id'],
			EnrolmentStatus::tryFrom( (int) $row['status'] ) ?? EnrolmentStatus::ENDED,
			(int) $row['cycle'],
			(string) $row['enrolled_at'],
			null === $row['access_until'] ? null : (string) $row['access_until'],
			null === $row['ended_at'] ? null : (string) $row['ended_at']
		);
	}

	public function is_active(): bool {
		return EnrolmentStatus::ACTIVE === $this->status
			&& ( null === $this->access_until || $this->access_until > \RoosterLMS\Core\Clock::now() );
	}
}
