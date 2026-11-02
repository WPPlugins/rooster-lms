<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum ItemState: int {
	case ACTIVE  = 1;
	case REMOVED = 2;
}
