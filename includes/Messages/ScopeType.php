<?php

namespace RoosterLMS\Messages;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ScopeType: int {
	case SITE     = 0;
	case COURSE   = 1;
	case CATEGORY = 2;
	case LESSON   = 3;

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

	public function rank(): int {
		return match ( $this ) {
			self::SITE => 0,
			self::CATEGORY => 1,
			self::COURSE => 2,
			self::LESSON => 3,
		};
	}
}
