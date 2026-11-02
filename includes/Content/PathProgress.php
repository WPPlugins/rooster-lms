<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum PathProgress: string {
	case NOT_ENROLLED = 'not_enrolled';
	case NOT_STARTED  = 'not_started';
	case IN_PROGRESS  = 'in_progress';
	case COMPLETED    = 'completed';
}
