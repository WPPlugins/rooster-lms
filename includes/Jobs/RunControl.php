<?php

namespace RoosterLMS\Jobs;

defined( 'ABSPATH' ) || exit;

enum RunControl: int {
	case NONE   = 0;
	case PAUSE  = 1;
	case CANCEL = 2;
}
