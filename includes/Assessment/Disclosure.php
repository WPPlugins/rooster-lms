<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum Disclosure: int {
	case AFTER_EACH_QUESTION = 1;
	case AFTER_ATTEMPT       = 2;
	case AFTER_WINDOW        = 3;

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
			self::AFTER_EACH_QUESTION => __( 'Show the correct answer after each question', 'rooster-lms' ),
			self::AFTER_ATTEMPT => __( 'Show results after the attempt', 'rooster-lms' ),
			self::AFTER_WINDOW => __( 'Show results after the exam window closes, for the whole class', 'rooster-lms' ),
		};
	}
}
