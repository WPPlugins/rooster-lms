<?php

namespace RoosterLMS\CourseInfo;

defined( 'ABSPATH' ) || exit;

enum CourseTextKind: int {
	case ABOUT            = 1;
	case NOTICE           = 2;
	case COMING_SOON      = 3;
	case CERTIFICATE_INFO = 4;
	case ACCESS_DEVICES   = 5;
	case SUBTITLE = 6;

	public function field(): string {
		return match ( $this ) {
			self::ABOUT => 'about',
			self::NOTICE => 'notice',
			self::COMING_SOON => 'coming_soon',
			self::CERTIFICATE_INFO => 'certificate_info',
			self::ACCESS_DEVICES => 'access_devices',
			self::SUBTITLE => 'subtitle',
		};
	}

	public static function from_field( string $field ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->field() === $field ) {
				return $case;
			}
		}
		return null;
	}
}
