<?php

namespace RoosterLMS\Enrolment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AccessReason: string {
	case OK                = 'ok';
	case PREVIEW           = 'preview';
	case STAFF             = 'staff';
	case NOT_LOGGED_IN     = 'not_logged_in';
	case NOT_ENROLLED      = 'not_enrolled';
	case ENROLMENT_ENDED   = 'enrolment_ended';
	case ENROLMENT_EXPIRED = 'enrolment_expired';
	case COURSE_NOT_FOUND  = 'course_not_found';
	case COURSE_NOT_ACTIVE = 'course_not_active';
	case NOT_VISIBLE       = 'not_visible';
	case ITEM_NOT_FOUND    = 'item_not_found';
	case ITEM_REMOVED      = 'item_removed';
	case NOT_OPEN          = 'not_open';
	case ALREADY_ENROLLED  = 'already_enrolled';
	case LOCKED_SEQUENCE   = 'locked_sequence';
	case LOCKED_DATE       = 'locked_date';

	case CONTENT_CONTROLLED = 'content_controlled';
	case NOT_IN_PROGRAMME   = 'not_in_programme';

	case LOCKED_PREREQUISITE = 'locked_prerequisite';

	case MANAGER = 'manager';

	case NOT_IN_SCOPE = 'not_in_scope';

	case OFFERING_CLOSED = 'offering_closed';

	case NOT_LAUNCHED = 'not_launched';

	case COURSE_ARCHIVED = 'course_archived';

	public function is_staff(): bool {
		return self::STAFF === $this || self::MANAGER === $this;
	}

	public function error_code(): \RoosterLMS\Domain\ErrorCode {
		return match ( $this ) {
			self::NOT_ENROLLED, self::ENROLMENT_ENDED, self::ENROLMENT_EXPIRED, self::NOT_LOGGED_IN => \RoosterLMS\Domain\ErrorCode::NOT_ENROLLED,
			self::LOCKED_SEQUENCE, self::LOCKED_DATE, self::LOCKED_PREREQUISITE, self::NOT_LAUNCHED => \RoosterLMS\Domain\ErrorCode::LOCKED,
			self::CONTENT_CONTROLLED, self::NOT_IN_PROGRAMME, self::NOT_IN_SCOPE, self::OFFERING_CLOSED, self::COURSE_ARCHIVED => \RoosterLMS\Domain\ErrorCode::FORBIDDEN,
			default => \RoosterLMS\Domain\ErrorCode::NOT_FOUND,
		};
	}
}
