<?php

namespace RoosterLMS\Jobs;

defined( 'ABSPATH' ) || exit;

interface RunErrors {

	public function errors( Run $run ): int;
}
