<?php

namespace RoosterLMS\Enrolment;

defined( 'ABSPATH' ) || exit;

enum GrantOutcome: string {
	case CREATED        = 'created';
	case REACTIVATED    = 'reactivated';
	case SOURCE_ADDED   = 'source_added';
	case SOURCE_REMOVED = 'source_removed';
	case REVOKED        = 'revoked';
	case UNCHANGED      = 'unchanged';
}
