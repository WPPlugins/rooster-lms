<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

enum ObjectType: int {
	case COURSE = 1;
	case UNIT   = 2;
	case PLAN = 3;
	case PERSON = 4;
	case CERT_TEMPLATE = 5;
}
