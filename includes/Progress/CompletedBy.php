<?php

namespace RoosterLMS\Progress;

defined( 'ABSPATH' ) || exit;

enum CompletedBy: int {
	case NONE    = 0;
	case LEARNER = 1;
	case SYSTEM  = 2;
	case ADMIN   = 3;
	case IMPORT  = 4;
	case CONTENT = 5;
	case MEDIA   = 6;
}
