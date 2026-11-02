<?php

namespace RoosterLMS\Commerce;

defined( 'ABSPATH' ) || exit;

final class SaleGrant {

	public function __construct(
		public readonly array $grant_ids = array(),
		public readonly int $assignment_id = 0,
		public readonly ?string $access_until = null,
		public readonly int $flags = 0
	) {}
}
