<?php

namespace RoosterLMS\Activities;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum CompletionRule: int {
	case OPENED   = 1;
	case FINISHED = 2;
	case PASSED   = 3;
	case MANUAL   = 4;

	public const DEFAULT_RULE = self::FINISHED;

	public function slug(): string {
		return match ( $this ) {
			self::OPENED => 'opened',
			self::FINISHED => 'finished',
			self::PASSED => 'passed',
			self::MANUAL => 'manual',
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
			self::OPENED => __( 'The learner opens it', 'rooster-lms' ),
			self::FINISHED => __( 'The learner finishes it', 'rooster-lms' ),
			self::PASSED => __( 'The learner passes it', 'rooster-lms' ),
			self::MANUAL => __( 'The learner marks it complete', 'rooster-lms' ),
		};
	}
}
