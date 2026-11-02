<?php

namespace RoosterLMS\Commerce;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum OfferTarget: int {
	case COURSE    = 1;
	case SECTIONS  = 2;
	case LESSON    = 3;
	case PLAN      = 4;
	case ADMISSION = 5;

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
