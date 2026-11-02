<?php

namespace RoosterLMS\Ledger;

use RoosterLMS\Domain\Actor;

defined( 'ABSPATH' ) || exit;

final class Event {

	public function __construct(
		public readonly Verb $verb,
		public readonly Actor $actor,
		public readonly int $user_id = 0,
		public readonly int $course_id = 0,
		public readonly int $item_id = 0,
		public readonly int $org_id = 0,
		public readonly int $cycle = 0,
		public readonly ?float $value = null,
		public readonly int $ref_id = 0,
		public readonly ?string $occurred_at = null
	) {}
}
