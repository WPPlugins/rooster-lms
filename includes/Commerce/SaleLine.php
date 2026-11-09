<?php

namespace RoosterLMS\Commerce;

defined( 'ABSPATH' ) || exit;

final class SaleLine {

	public function __construct(
		public readonly int $order_item_id,
		public readonly int $order_id,
		public readonly int $user_id,
		public readonly int $offer_id,
		public readonly int $qty = 1,
		public readonly string $paid_at = '',
		public readonly string $ordered_at = ''
	) {}

	public function placed_before_archive( int $course_id ): bool {
		$course = $course_id > 0 ? \RoosterLMS\Domain\Services::course_repo()->get( $course_id ) : null;
		return null !== $course && $course->is_archived() && '' !== $this->ordered_at && null !== $course->archived_at
			&& strcmp( $this->ordered_at, (string) $course->archived_at ) <= 0;
	}
}
