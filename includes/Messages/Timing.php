<?php

namespace RoosterLMS\Messages;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum Timing: int {
	case ON_EVENT = 0;
	case BEFORE   = 1;
	case AFTER    = 2;
	case AT_TIME  = 3;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public function is_timed(): bool {
		return self::ON_EVENT !== $this;
	}
}
