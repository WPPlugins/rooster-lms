<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum UnlockRule: int {
	case NONE                 = 0;
	case AFTER_PREVIOUS       = 1;
	case DAYS_AFTER_ENROLMENT = 2;
	case ON_DATE              = 3;
}
