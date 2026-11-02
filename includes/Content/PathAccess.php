<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum PathAccess: string {
	case ENROLLED  = 'enrolled';
	case CAN_ENROL = 'can_enrol';
	case ASK       = 'ask';
	case ENDED     = 'ended';
}
