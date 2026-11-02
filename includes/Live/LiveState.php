<?php

namespace RoosterLMS\Live;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum LiveState: int {
	case UPCOMING = 1;
	case OPEN     = 2;
	case RUNNING  = 3;
	case ENDED    = 4;

	public function slug(): string {
		return match ( $this ) {
			self::UPCOMING => 'upcoming',
			self::OPEN => 'open',
			self::RUNNING => 'running',
			self::ENDED => 'ended',
		};
	}

	public function can_join(): bool {
		return self::OPEN === $this || self::RUNNING === $this;
	}
}
