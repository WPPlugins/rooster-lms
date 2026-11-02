<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum QuizResult: int {
	case NONE   = 0;
	case PASSED = 1;
	case FAILED = 2;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function label(): string {
		return match ( $this ) {
			self::NONE => __( 'No result yet', 'rooster-lms' ),
			self::PASSED => __( 'Passed', 'rooster-lms' ),
			self::FAILED => __( 'Not passed', 'rooster-lms' ),
		};
	}
}
