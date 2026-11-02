<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

interface OccurrenceSync {

	public function cancel_occurrence( Session $s, Occurrence $o ): void;

	public function move_occurrence( Session $s, Occurrence $o, string $old_starts_at ): void;
}
