<?php

namespace RoosterLMS\Categories;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum CourseOrder: int {
	case MANUAL     = 1;
	case TITLE      = 2;
	case NEWEST     = 3;
	case POPULARITY = 4;

	public function slug(): string {
		return strtolower( $this->name );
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
			self::MANUAL => __( 'Manual order', 'rooster-lms' ),
			self::TITLE => __( 'Title', 'rooster-lms' ),
			self::NEWEST => __( 'Newest first', 'rooster-lms' ),
			self::POPULARITY => __( 'Most learners first', 'rooster-lms' ),
		};
	}
}
