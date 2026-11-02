<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

interface AttendanceSource {

	public function attendance_ready( Session $s, Occurrence $o ): bool;

	public function participants( Session $s, Occurrence $o ): array;
}
