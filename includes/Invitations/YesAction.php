<?php

namespace RoosterLMS\Invitations;

defined( 'ABSPATH' ) || exit;

enum YesAction: int {
	case NONE        = 0;
	case REGISTER    = 1;
	case ENROL       = 2;
	case JOIN_COHORT = 3;
}
