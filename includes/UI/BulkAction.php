<?php

namespace RoosterLMS\UI;

defined( 'ABSPATH' ) || exit;

final class BulkAction {

	public function __construct(
		public readonly string $key,
		public readonly string $label,
		public readonly string $variant = 'secondary',
		public readonly string $confirm = ''
	) {}
}
