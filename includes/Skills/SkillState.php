<?php

namespace RoosterLMS\Skills;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum SkillState: int {
	case ACTIVE   = 1;
	case ARCHIVED = 3;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function label(): string {
		return match ( $this ) {
			self::ACTIVE => __( 'Active', 'rooster-lms' ),
			self::ARCHIVED => __( 'Archived', 'rooster-lms' ),
		};
	}
}
