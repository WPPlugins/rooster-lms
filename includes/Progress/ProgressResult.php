<?php

namespace RoosterLMS\Progress;

defined( 'ABSPATH' ) || exit;

enum ProgressResult: int {
	case NONE   = 0;
	case PASSED = 1;
	case FAILED = 2;
}
