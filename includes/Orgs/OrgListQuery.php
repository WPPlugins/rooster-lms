<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class OrgListQuery {

	public function __construct(
		public readonly string $search = '',
		public readonly ?OrgStatus $status = null,
		public readonly int $page = 1,
		public readonly int $per_page = 20,
		public readonly string $external_id = '',
		public readonly string $lang = ''
	) {}
}
