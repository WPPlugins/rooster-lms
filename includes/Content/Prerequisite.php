<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Prerequisite {

	public function __construct(
		public readonly int $course_id,
		public readonly int $requires_course_id,
		public readonly PrereqRule $rule = PrereqRule::COMPLETED,
		public readonly int $min_percent = 100
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['course_id'],
			(int) $row['requires_course_id'],
			PrereqRule::tryFrom( (int) $row['rule'] ) ?? PrereqRule::COMPLETED,
			max( 1, min( 100, (int) $row['min_percent'] ) )
		);
	}

	public function met_by( ?int $status, ?int $percent ): bool {
		if ( null === $status ) {
			return false;
		}
		if ( 2 === $status ) {
			return true;
		}
		return PrereqRule::PERCENT === $this->rule && (int) $percent >= $this->min_percent;
	}
}
