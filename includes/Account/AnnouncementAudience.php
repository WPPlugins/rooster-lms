<?php

namespace RoosterLMS\Account;

defined( 'ABSPATH' ) || exit;

enum AnnouncementAudience: int {
	case SCOPE            = 1;
	case EARLIER_LEARNERS = 2;
}
