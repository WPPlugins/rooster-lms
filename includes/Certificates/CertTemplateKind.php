<?php

namespace RoosterLMS\Certificates;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum CertTemplateKind: int {
	case COURSE     = 1;
	case ATTENDANCE = 2;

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

	public function tab(): string {
		return self::ATTENDANCE === $this ? 'events' : 'courses';
	}

	public function label(): string {
		return self::ATTENDANCE === $this
			? __( 'Attendance at live events', 'rooster-lms' )
			: __( 'Course completion', 'rooster-lms' );
	}
}
