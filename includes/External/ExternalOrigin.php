<?php

namespace RoosterLMS\External;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ExternalOrigin: int {
	case MANUAL      = 1;
	case MASTERSTUDY = 2;
	case UDEMY_API   = 3;
	case RAKUTEN     = 4;

	public function slug(): string {
		return strtolower( $this->name );
	}
}
