<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

enum MemberOutcome: string {
	case ADDED         = 'added';
	case REJOINED      = 'rejoined';
	case ROLES_CHANGED = 'roles_changed';
	case UNCHANGED     = 'unchanged';
	case REMOVED       = 'removed';
	case UPDATED       = 'updated';
}
