<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum WindowKind: int {
	case NONE     = 0;
	case DATES    = 1;
	case RELATIVE = 2;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $s ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $s ) {
				return $case;
			}
		}
		return null;
	}
}
