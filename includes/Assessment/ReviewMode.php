<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

enum ReviewMode: string {
	case SCORE           = 'score';
	case ANSWERS         = 'answers';
	case FULL_AFTER_PASS = 'full_after_pass';
	case FULL            = 'full';
}
