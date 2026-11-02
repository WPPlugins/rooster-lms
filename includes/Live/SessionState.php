<?php

namespace RoosterLMS\Live;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum SessionState: int {
	case ACTIVE    = 1;
	case CANCELLED = 2;
	case TRASHED   = 3;

	public function slug(): string {
		return match ( $this ) {
			self::ACTIVE => 'active',
			self::CANCELLED => 'cancelled',
			self::TRASHED => 'trashed',
		};
	}
}
