<?php

namespace RoosterLMS\Plans;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AssignmentSource: int {
	case MANUAL       = 1;
	case ORDER        = 2;
	case SUBSCRIPTION = 3;
	case APPLICATION  = 4;
	case IMPORT       = 5;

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
