<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class PrereqStatus {

	public function __construct(
		public readonly bool $met,
		public readonly array $missing = array()
	) {}
}
