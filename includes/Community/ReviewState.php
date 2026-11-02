<?php

namespace RoosterLMS\Community;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ReviewState: int {
	case PENDING  = 1;
	case APPROVED = 2;
	case REJECTED = 3;
	case TRASHED  = 4;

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
			self::PENDING => __( 'Awaiting approval', 'rooster-lms' ),
			self::APPROVED => __( 'Approved', 'rooster-lms' ),
			self::REJECTED => __( 'Rejected', 'rooster-lms' ),
			self::TRASHED => __( 'In the trash', 'rooster-lms' ),
		};
	}
}
