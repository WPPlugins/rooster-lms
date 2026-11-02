<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AnswerVerdict: int {
	case PENDING  = 0;
	case CORRECT  = 1;
	case PARTIAL  = 2;
	case WRONG    = 3;
	case RECORDED = 4;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function of_points( float $points, float $max ): self {
		if ( $points <= 0.0 && $max > 0.0 ) {
			return self::WRONG;
		}
		return $points + 0.005 >= $max ? self::CORRECT : self::PARTIAL;
	}

	public function label(): string {
		return match ( $this ) {
			self::PENDING => __( 'Waiting for grading', 'rooster-lms' ),
			self::CORRECT => __( 'Correct', 'rooster-lms' ),
			self::PARTIAL => __( 'Partly correct', 'rooster-lms' ),
			self::WRONG => __( 'Incorrect', 'rooster-lms' ),
			self::RECORDED => __( 'Recorded', 'rooster-lms' ),
		};
	}
}
