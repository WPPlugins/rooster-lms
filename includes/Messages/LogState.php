<?php

namespace RoosterLMS\Messages;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum LogState: int {
	case INVALIDATED = -1;
	case PREPARED    = 0;
	case SENT        = 1;
	case FAILED      = 2;
	case SUPPRESSED  = 3;

	public function slug(): string {
		return strtolower( $this->name );
	}
}
