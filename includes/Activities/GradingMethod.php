<?php

namespace RoosterLMS\Activities;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum GradingMethod: int {
	case HIGHEST = 1;
	case LATEST  = 2;
	case FIRST   = 3;
	case AVERAGE = 4;

	public const DEFAULT_METHOD = self::HIGHEST;

	public function slug(): string {
		return match ( $this ) {
			self::HIGHEST => 'highest',
			self::LATEST => 'latest',
			self::FIRST => 'first',
			self::AVERAGE => 'average',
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
			self::HIGHEST => __( 'Highest try', 'rooster-lms' ),
			self::LATEST => __( 'Latest try', 'rooster-lms' ),
			self::FIRST => __( 'First try', 'rooster-lms' ),
			self::AVERAGE => __( 'Average of the tries', 'rooster-lms' ),
		};
	}
}
