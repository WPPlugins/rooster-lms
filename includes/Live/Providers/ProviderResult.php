<?php

namespace RoosterLMS\Live\Providers;

defined( 'ABSPATH' ) || exit;

final class ProviderResult {

	public function __construct(
		public readonly string $provider_ref = '',
		public readonly string $join_url = '',
		public readonly string $host_url = '',
		public readonly ?string $password = null,
		public readonly int $eroom_post_id = 0,
		public readonly array $occurrences = array(),
		public readonly array $options = array()
	) {}
}
