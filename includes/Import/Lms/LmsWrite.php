<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;

defined( 'ABSPATH' ) || exit;

final class LmsWrite {

	public function __construct(
		public readonly ImportObject $type,
		public readonly int $object_id,
		public readonly LedgerMode $mode = LedgerMode::COPIED,
		public readonly ?array $prev = null
	) {}
}
