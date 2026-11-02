<?php

namespace RoosterLMS\Points;

defined( 'ABSPATH' ) || exit;

enum PointsObject: int {
	case NONE        = 0;
	case USER        = 1;
	case COURSE      = 2;
	case UNIT        = 3;
	case COHORT      = 4;
	case CERTIFICATE = 5;
	case SOURCE      = 9;

	public function slug(): string {
		return match ( $this ) {
			self::NONE        => 'none',
			self::USER        => 'user',
			self::COURSE      => 'course',
			self::UNIT        => 'unit',
			self::COHORT      => 'cohort',
			self::CERTIFICATE => 'certificate',
			self::SOURCE      => 'source',
		};
	}
}
