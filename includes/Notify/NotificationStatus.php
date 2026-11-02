<?php

namespace RoosterLMS\Notify;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum NotificationStatus: int {
	case PENDING = 1;
	case SENT    = 2;
	case SKIPPED = 3;
	case FAILED  = 4;

	public function slug(): string {
		return strtolower( $this->name );
	}
}
