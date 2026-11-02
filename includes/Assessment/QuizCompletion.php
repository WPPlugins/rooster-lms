<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

enum QuizCompletion: int {
	case PASS    = 1;
	case ATTEMPT = 2;
}
