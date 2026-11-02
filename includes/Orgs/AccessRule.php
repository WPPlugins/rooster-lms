<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class AccessRule {

	public function __construct(
		public readonly int $job_role_id,
		public readonly int $course_id,
		public readonly int $item_id = 0
	) {}

	public function key(): string {
		return $this->job_role_id . ':' . $this->course_id . ':' . $this->item_id;
	}

	public static function from_array( $data ): ?self {
		if ( ! is_array( $data ) ) {
			return null;
		}
		$job_role = (int) ( $data['job_role_id'] ?? 0 );
		$course   = (int) ( $data['course_id'] ?? 0 );
		$item     = (int) ( $data['item_id'] ?? 0 );
		return $job_role > 0 && $course > 0 && $item >= 0 ? new self( $job_role, $course, $item ) : null;
	}
}
