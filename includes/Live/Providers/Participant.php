<?php

namespace RoosterLMS\Live\Providers;

defined( 'ABSPATH' ) || exit;

final class Participant {

	public function __construct(
		public readonly string $email = '',
		public readonly string $external_id = '',
		public readonly string $joined_at = '',
		public readonly string $left_at = '',
		public readonly int $seconds = 0
	) {}
}
