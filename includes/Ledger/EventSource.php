<?php

namespace RoosterLMS\Ledger;

defined( 'ABSPATH' ) || exit;

enum EventSource: int {
	case SYSTEM  = 0;
	case LEARNER = 1;
	case ADMIN   = 2;
	case MANAGER = 3;
	case RULE    = 4;
	case IMPORT  = 5;
	case API     = 6;
	case BRIDGE  = 7;
	case JOB     = 8;
}
