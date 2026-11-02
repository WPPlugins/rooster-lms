<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum SubmissionStatus: int {
	case DRAFT     = 1;
	case SUBMITTED = 2;
	case PASSED    = 3;
	case FAILED    = 4;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function label(): string {
		return match ( $this ) {
			self::DRAFT => __( 'Draft', 'rooster-lms' ),
			self::SUBMITTED => __( 'Waiting for grading', 'rooster-lms' ),
			self::PASSED => __( 'Passed', 'rooster-lms' ),
			self::FAILED => __( 'Not passed', 'rooster-lms' ),
		};
	}

	public static function from_masterstudy( string $ms ): ?self {
		return match ( strtolower( trim( $ms ) ) ) {
			'draft', '' => self::DRAFT,
			'pending' => self::SUBMITTED,
			'passed' => self::PASSED,
			'not_passed' => self::FAILED,
			default => null,
		};
	}

	public function is_graded(): bool {
		return self::PASSED === $this || self::FAILED === $this;
	}
}
