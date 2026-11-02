<?php

namespace RoosterLMS\Certificates;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum CertificateKind: int {
	case COURSE     = 1;
	case OCCURRENCE = 2;
	case SERIES     = 3;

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

	public function is_attendance(): bool {
		return self::COURSE !== $this;
	}

	public static function attendance(): array {
		return array( self::OCCURRENCE, self::SERIES );
	}

	public function template_kind(): CertTemplateKind {
		return $this->is_attendance() ? CertTemplateKind::ATTENDANCE : CertTemplateKind::COURSE;
	}

	public function label(): string {
		return $this->is_attendance()
			? _x( 'Attendance', 'certificate kind', 'rooster-lms' )
			: _x( 'Course completion', 'certificate kind', 'rooster-lms' );
	}

	public function document_title(): string {
		return $this->is_attendance()
			? __( 'Certificate of attendance', 'rooster-lms' )
			: __( 'Certificate', 'rooster-lms' );
	}
}
