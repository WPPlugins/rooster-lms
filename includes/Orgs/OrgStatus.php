<?php

namespace RoosterLMS\Orgs;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum OrgStatus: int {
	case ACTIVE    = 1;
	case SUSPENDED = 2;
	case ARCHIVED  = 3;
	case PENDING   = 4;
	case DELETED   = 5;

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
