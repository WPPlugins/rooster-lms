<?php

namespace RoosterLMS\Messages;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum LogObject: int {
	case NONE         = 0;
	case OCCURRENCE   = 1;
	case INVITATION   = 2;
	case COURSE       = 3;
	case NOTIFICATION = 4;
	case TEST         = 5;
	case ASSIGNMENT   = 6;
	case EVENT        = 7;

	public function slug(): string {
		return strtolower( $this->name );
	}
}
