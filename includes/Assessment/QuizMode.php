<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum QuizMode: int {
	case GRADED   = 1;
	case PRACTICE = 2;
	case SURVEY   = 3;
	case BANK     = 4;

	public static function from_slug( string $s ): ?self {
		foreach ( self::cases() as $mode ) {
			if ( $mode->slug() === $s ) {
				return $mode;
			}
		}
		return null;
	}

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function label(): string {
		return match ( $this ) {
			self::GRADED => __( 'Graded', 'rooster-lms' ),
			self::PRACTICE => __( 'Practice', 'rooster-lms' ),
			self::SURVEY => __( 'Survey', 'rooster-lms' ),
			self::BANK => __( 'Question bank', 'rooster-lms' ),
		};
	}

	public function decides_result(): bool {
		return self::GRADED === $this;
	}

	public function scores(): bool {
		return self::SURVEY !== $this;
	}

	public function completes_on_submit(): bool {
		return self::PRACTICE === $this || self::SURVEY === $this;
	}

	public function is_bank(): bool {
		return self::BANK === $this;
	}
}
