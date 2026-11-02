<?php

namespace RoosterLMS\Progress;

defined( 'ABSPATH' ) || exit;

enum ProgressFlag: int {
	case DATES_ESTIMATED = 1;
	case IMPORTED        = 2;
	case FORCED          = 4;
	case DATE_UNKNOWN    = 8;
}
