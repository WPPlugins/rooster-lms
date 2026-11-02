<?php

namespace RoosterLMS\Invitations;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum InviteeSource: int {
	case EARLIER      = 1;
	case CSV          = 2;
	case ORGANISATION = 3;
	case NEWSLETTER   = 4;
	case EXTERNAL     = 5;
	case MANUAL       = 6;
	case INTEREST     = 7;

	public function slug(): string {
		return match ( $this ) {
			self::EARLIER => 'earlier',
			self::CSV => 'csv',
			self::ORGANISATION => 'organisation',
			self::NEWSLETTER => 'newsletter',
			self::EXTERNAL => 'external',
			self::MANUAL => 'manual',
			self::INTEREST => 'interest',
		};
	}

	public function label(): string {
		return match ( $this ) {
			self::EARLIER => __( 'Earlier learners', 'rooster-lms' ),
			self::CSV => __( 'CSV list', 'rooster-lms' ),
			self::ORGANISATION => __( 'Organisation', 'rooster-lms' ),
			self::NEWSLETTER => __( 'Newsletter list', 'rooster-lms' ),
			self::EXTERNAL => __( 'External list', 'rooster-lms' ),
			self::MANUAL => __( 'Added by hand', 'rooster-lms' ),
			self::INTEREST => __( 'Asked to be notified', 'rooster-lms' ),
		};
	}
}
