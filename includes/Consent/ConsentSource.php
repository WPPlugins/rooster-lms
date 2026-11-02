<?php

namespace RoosterLMS\Consent;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ConsentSource: int {
	case NONE         = 0;
	case CHECKOUT     = 1;
	case SETTINGS     = 2;
	case UNSUBSCRIBE  = 3;
	case ADMIN        = 4;
	case IMPORT       = 5;
	case REGISTRATION = 6;
	case EVENTS       = 7;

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
