<?php

namespace RoosterLMS\Orgs;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum CohortKind: int {
	case COURSE_INTAKE = 1;
	case PROGRAMME     = 2;

	public function slug(): string {
		return strtolower( $this->name );
	}
}
