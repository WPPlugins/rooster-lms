<?php

namespace RoosterLMS\Persons;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum GroupState: int {
	case ACTIVE   = 1;
	case HIDDEN   = 2;
	case ARCHIVED = 3;

	public function slug(): string {
		return match ( $this ) {
			self::ACTIVE => 'active',
			self::HIDDEN => 'hidden',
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
