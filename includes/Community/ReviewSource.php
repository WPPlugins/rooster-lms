<?php

namespace RoosterLMS\Community;

defined( 'ABSPATH' ) || exit;

enum ReviewSource: int {
	case SITE          = 1;
	case IMPORT        = 2;
	case FEEDBACK_FORM = 3;
	case UDEMY = 4;
}
