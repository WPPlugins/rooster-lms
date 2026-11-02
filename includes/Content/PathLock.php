<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum PathLock: string {
	case PREREQUISITES = 'prerequisites';
	case CYCLE         = 'cycle';
}
