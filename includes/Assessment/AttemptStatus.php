<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AttemptStatus: int {
	case OPEN         = 1;
	case SUBMITTED    = 2;
	case GRADED       = 3;
	case NEEDS_REVIEW = 4;
	case ABANDONED    = 5;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function counts(): bool {
		return self::OPEN !== $this;
	}

	public function label(): string {
		return match ( $this ) {
			self::OPEN => __( 'In progress', 'rooster-lms' ),
			self::SUBMITTED => __( 'Submitted', 'rooster-lms' ),
			self::GRADED => __( 'Graded', 'rooster-lms' ),
			self::NEEDS_REVIEW => __( 'Waiting for grading', 'rooster-lms' ),
			self::ABANDONED => __( 'Closed after the time limit', 'rooster-lms' ),
		};
	}
}
