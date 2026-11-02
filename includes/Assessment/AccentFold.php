<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

enum AccentFold: string {
	case NEVER  = 'never';
	case CAPS   = 'caps';
	case ALWAYS = 'always';
}
