<?php

namespace RoosterLMS\Enrolment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum EnrolmentStatus: int {
	case ACTIVE  = 1;
	case EXPIRED = 2;
	case ENDED   = 3;
	case PENDING = 4;

	public function slug(): string {
		return match ( $this ) {
			self::ACTIVE => 'active',
			self::EXPIRED => 'expired',
			self::ENDED => 'ended',
			self::PENDING => 'pending',
		};
	}

	public function label(): string {
		return match ( $this ) {
			self::ACTIVE => __( 'Active', 'rooster-lms' ),
			self::EXPIRED => __( 'Expired', 'rooster-lms' ),
			self::ENDED => _x( 'Ended', 'enrolment status', 'rooster-lms' ),
			self::PENDING => __( 'Pending', 'rooster-lms' ),
		};
	}
}
