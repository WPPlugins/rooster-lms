<?php

namespace RoosterLMS\Invitations;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum InviteeState: int {
	case QUEUED     = 0;
	case SENT       = 1;
	case FAILED     = 2;
	case SUPPRESSED = 3;

	public function label(): string {
		return match ( $this ) {
			self::QUEUED => __( 'Not sent yet', 'rooster-lms' ),
			self::SENT => __( 'Sent', 'rooster-lms' ),
			self::FAILED => __( 'Failed', 'rooster-lms' ),
			self::SUPPRESSED => __( 'Not sent (no consent)', 'rooster-lms' ),
		};
	}
}
