<?php

namespace RoosterLMS\Jobs;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum RunStatus: int {
	case QUEUED    = 1;
	case RUNNING   = 2;
	case DONE      = 3;
	case PAUSED    = 4;
	case FAILED    = 5;
	case UNDONE    = 6;
	case CANCELLED = 7;

	public function is_final(): bool {
		return in_array( $this, array( self::DONE, self::FAILED, self::UNDONE, self::CANCELLED ), true );
	}

	public function slug(): string {
		return strtolower( $this->name );
	}
}
