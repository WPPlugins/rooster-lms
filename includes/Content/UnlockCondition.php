<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum UnlockCondition: string {
	case COURSE   = 'course';
	case PREVIOUS = 'previous';
	case DAYS     = 'days';
	case DATE     = 'date';
}
