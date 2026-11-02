<?php

namespace RoosterLMS\Live;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum Placement: int {
	case STANDALONE = 0;
	case LESSON     = 1;
	case ACTIVITY   = 2;

	public function slug(): string {
		return match ( $this ) {
			self::STANDALONE => 'standalone',
			self::LESSON => 'lesson',
			self::ACTIVITY => 'activity',
		};
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public function in_course(): bool {
		return self::STANDALONE !== $this;
	}
}
