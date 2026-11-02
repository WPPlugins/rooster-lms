<?php

namespace RoosterLMS\Progress;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ProgressStatus: int {
	case NOT_STARTED = 0;
	case IN_PROGRESS = 1;
	case COMPLETED   = 2;

	public function slug(): string {
		return match ( $this ) {
			self::NOT_STARTED => 'not_started',
			self::IN_PROGRESS => 'in_progress',
			self::COMPLETED => 'completed',
		};
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $status ) {
			if ( $status->slug() === $slug ) {
				return $status;
			}
		}
		return null;
	}

	public function label(): string {
		return match ( $this ) {
			self::NOT_STARTED => __( 'Not started', 'rooster-lms' ),
			self::IN_PROGRESS => __( 'In progress', 'rooster-lms' ),
			self::COMPLETED => __( 'Completed', 'rooster-lms' ),
		};
	}
}
