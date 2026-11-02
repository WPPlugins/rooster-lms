<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum CompletionRule: int {
	case ALL_REQUIRED = 1;
	case PERCENT      = 2;
	case FINAL_QUIZ   = 3;
}
