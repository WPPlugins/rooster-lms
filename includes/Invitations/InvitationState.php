<?php

namespace RoosterLMS\Invitations;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum InvitationState: int {
	case DRAFT     = 1;
	case SCHEDULED = 2;
	case SENDING   = 3;
	case SENT      = 4;
	case CANCELLED = 5;

	public function slug(): string {
		return strtolower( $this->name );
	}
}
