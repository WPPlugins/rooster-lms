<?php

namespace RoosterLMS\Consent;

defined( 'ABSPATH' ) || exit;

enum SuppressionSource: int {
	case ERASED = 1;

	case DELETED = 2;

	case GUEST_STOP = 3;
}
