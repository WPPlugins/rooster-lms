<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

interface RecordingSource {

	public function recordings( Session $s, Occurrence $o ): array;

	public function download( Session $s, RemoteRecording $r, string $path, int $offset = 0 ): int;
}
