<?php

namespace RoosterLMS\Plans;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AssignmentStatus: int {
	case PENDING   = 1;
	case ACTIVE    = 2;
	case GRACE     = 3;
	case LAPSED    = 4;
	case CANCELLED = 5;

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
}
