<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum WindowAnchor: int {
	case CHAPTER_AVAILABLE = 1;
	case ITEM_AVAILABLE    = 2;
	case ENROLMENT         = 3;
	case COHORT_START      = 4;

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
