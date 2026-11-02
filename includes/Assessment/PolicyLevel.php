<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum PolicyLevel: int {
	case BUILT_IN   = 0;
	case QUIZ       = 1;
	case PLACEMENT  = 2;
	case ORG_ALL    = 3;
	case ORG        = 4;
	case COHORT_ALL = 5;
	case COHORT     = 6;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function of_row( int $item_id, int $org_id, int $cohort_id ): ?self {
		if ( $org_id <= 0 ) {
			return $item_id > 0 && $cohort_id <= 0 ? self::PLACEMENT : null;
		}
		if ( $cohort_id > 0 ) {
			return $item_id > 0 ? self::COHORT : self::COHORT_ALL;
		}
		return $item_id > 0 ? self::ORG : self::ORG_ALL;
	}

	public function is_org(): bool {
		return $this->value >= self::ORG_ALL->value;
	}

	public function label(): string {
		return match ( $this ) {
			self::BUILT_IN => __( 'Default', 'rooster-lms' ),
			self::QUIZ => __( 'Quiz', 'rooster-lms' ),
			self::PLACEMENT => __( 'Site', 'rooster-lms' ),
			self::ORG_ALL, self::ORG => __( 'Organisation', 'rooster-lms' ),
			self::COHORT_ALL, self::COHORT => __( 'Cohort', 'rooster-lms' ),
		};
	}
}
