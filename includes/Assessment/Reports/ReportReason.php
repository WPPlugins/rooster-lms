<?php

namespace RoosterLMS\Assessment\Reports;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ReportReason: int {
	case NOT_SHOWN = 1;
	case MARKING   = 2;
	case UNCLEAR   = 3;
	case OTHER     = 9;

	public function slug(): string {
		return match ( $this ) {
			self::NOT_SHOWN => 'not_shown',
			self::MARKING => 'marking',
			self::UNCLEAR => 'unclear',
			self::OTHER => 'other',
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
			self::NOT_SHOWN => __( 'My answer is not shown', 'rooster-lms' ),
			self::MARKING => __( 'The marking looks wrong', 'rooster-lms' ),
			self::UNCLEAR => __( 'The question or its options are unclear', 'rooster-lms' ),
			self::OTHER => __( 'Something else', 'rooster-lms' ),
		};
	}
}
