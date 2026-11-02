<?php

namespace RoosterLMS\Certificates;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum CertificateRule: int {
	case EACH_DATE = 1;
	case SERIES    = 2;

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

	public function kind(): CertificateKind {
		return self::SERIES === $this ? CertificateKind::SERIES : CertificateKind::OCCURRENCE;
	}

	public function label(): string {
		return self::SERIES === $this
			? __( 'The series: at least a share of its dates', 'rooster-lms' )
			: __( 'Each date attended', 'rooster-lms' );
	}
}
