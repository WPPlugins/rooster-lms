<?php

namespace RoosterLMS\Persons;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum PersonState: int {
	case PUBLISHED = 1;
	case DRAFT     = 2;
	case ARCHIVED  = 3;

	public function slug(): string {
		return match ( $this ) {
			self::PUBLISHED => 'published',
			self::DRAFT => 'draft',
			self::ARCHIVED => 'archived',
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
}
