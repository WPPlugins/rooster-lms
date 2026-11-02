<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum PrereqRule: int {
	case COMPLETED = 1;
	case PERCENT   = 2;
}
