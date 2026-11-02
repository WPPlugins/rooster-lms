<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum Delivery: int {
	case ALL        = 1;
	case SEQUENTIAL = 2;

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

	public function label(): string {
		return match ( $this ) {
			self::ALL => __( 'All questions on one page', 'rooster-lms' ),
			self::SEQUENTIAL => __( 'One question at a time', 'rooster-lms' ),
		};
	}
}
