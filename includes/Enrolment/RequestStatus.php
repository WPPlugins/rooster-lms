<?php

namespace RoosterLMS\Enrolment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum RequestStatus: int {
	case PENDING   = 1;
	case APPROVED  = 2;
	case REJECTED  = 3;
	case WITHDRAWN = 4;
	case CLOSED = 5;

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
			self::PENDING => __( 'Waiting for approval', 'rooster-lms' ),
			self::APPROVED => __( 'Approved', 'rooster-lms' ),
			self::REJECTED => __( 'Not accepted', 'rooster-lms' ),
			self::WITHDRAWN => __( 'Withdrawn', 'rooster-lms' ),
			self::CLOSED => __( 'Closed: the course was archived', 'rooster-lms' ),
		};
	}

	public function tone(): string {
		return match ( $this ) {
			self::PENDING => 'warning',
			self::APPROVED => 'success',
			self::REJECTED => 'destructive',
			self::WITHDRAWN, self::CLOSED => 'secondary',
		};
	}
}
