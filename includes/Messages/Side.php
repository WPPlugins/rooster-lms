<?php

namespace RoosterLMS\Messages;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum Side: int {
	case LEARNER = 1;
	case STAFF   = 2;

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

	public function label(): string {
		return self::LEARNER === $this ? __( 'To the learner', 'rooster-lms' ) : __( 'To staff', 'rooster-lms' );
	}
}
