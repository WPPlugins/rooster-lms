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
		public readonly string $paid_at = ''
	) {}
}
