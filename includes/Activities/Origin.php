<?php

namespace RoosterLMS\Activities;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum Origin: int {
	case SERVER   = 1;
	case CLIENT   = 2;
	case EXTERNAL = 3;

	public function slug(): string {
		return match ( $this ) {
			self::SERVER => 'server',
			self::CLIENT => 'client',
			self::EXTERNAL => 'external',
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

	public function label(): string {
		return match ( $this ) {
			self::SERVER => __( 'Graded by the site', 'rooster-lms' ),
			self::CLIENT => __( 'Reported by the browser', 'rooster-lms' ),
			self::EXTERNAL => __( 'Asserted by another system', 'rooster-lms' ),
		};
	}
}
