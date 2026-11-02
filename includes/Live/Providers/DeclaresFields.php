<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

interface DeclaresFields {

	public function fields( ?Session $s ): array;
}
