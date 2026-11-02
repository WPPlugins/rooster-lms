<?php

namespace RoosterLMS\Attendance;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AttendanceMethod: int {
	case QR          = 1;
	case MANUAL      = 2;
	case ZOOM        = 3;
	case PROVIDER    = 4;
	case DOOR        = 5;
	case MATERIAL_QR = 6;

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
}
