<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum QuestionState: int {
	case ACTIVE    = 1;
	case REMOVED   = 2;
	case SUSPENDED = 4;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function servable(): bool {
		return self::ACTIVE === $this;
	}
}
