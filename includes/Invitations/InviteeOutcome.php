<?php

namespace RoosterLMS\Invitations;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum InviteeOutcome: int {
	case NONE     = 0;
	case ATTENDED = 1;
	case ENROLLED = 2;
	case JOINED   = 3;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function label(): string {
		return match ( $this ) {
			self::NONE => __( 'None yet', 'rooster-lms' ),
			self::ATTENDED => __( 'Attended', 'rooster-lms' ),
			self::ENROLLED => __( 'Enrolled', 'rooster-lms' ),
			self::JOINED => __( 'Joined the cohort', 'rooster-lms' ),
		};
	}
}
