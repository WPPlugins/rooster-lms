<?php

namespace RoosterLMS\Invitations;

defined( 'ABSPATH' ) || exit;

enum InvitationKind: int {
	case RSVP         = 1;
	case ANNOUNCEMENT = 2;
	case INTEREST     = 3;
}
