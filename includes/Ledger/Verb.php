<?php

namespace RoosterLMS\Ledger;

defined( 'ABSPATH' ) || exit;

enum Verb: int {
	case GRANTED                 = 1;
	case REVOKED                 = 2;
	case ENROLLED                = 3;
	case ENDED                   = 4;
	case STARTED                 = 5;
	case ITEM_DONE               = 6;
	case COMPLETED               = 7;
	case PASSED                  = 8;
	case FAILED                  = 9;
	case RESET                   = 10;
	case REGRADED                = 11;
	case EXPIRED                 = 12;
	case GRANT_SOURCE_ADDED      = 13;
	case GRANT_SOURCE_REMOVED    = 14;
	case ORG_CREATED             = 20;
	case ORG_UPDATED             = 21;
	case ORG_STATUS_CHANGED      = 22;
	case MEMBER_ADDED            = 23;
	case MEMBER_REMOVED          = 24;
	case MEMBER_ROLES_CHANGED    = 25;
	case CATALOGUE_ADDED         = 26;
	case CATALOGUE_REMOVED       = 27;
	case COURSE_SETTINGS_CHANGED = 28;
	case CURRICULUM_CHANGED      = 29;
	case CATEGORY_CREATED        = 30;
	case CATEGORY_UPDATED        = 31;
	case CATEGORY_MOVED          = 32;
	case CATEGORY_REORDERED      = 33;
	case CATEGORY_DELETED        = 34;
	case COURSE_FILED            = 35;
	case COURSE_UNFILED          = 36;

	case CATEGORY_OBJECTS_REORDERED = 37;

	case MEMBER_UPDATED           = 38;
	case ORG_JOB_ROLES_CHANGED    = 39;
	case MATRIX_CHANGED           = 40;
	case COURSE_AUDIENCES_CHANGED = 41;
	case ITEM_RESULT              = 42;

	case ATTEMPT_SUBMITTED     = 43;
	case ATTEMPT_GRADED        = 44;
	case CERTIFICATE_ISSUED    = 45;
	case CERTIFICATE_REVOKED   = 46;
	case PREREQUISITES_CHANGED = 47;
	case ITEM_RULES_CHANGED    = 48;
	case QUESTION_VERSIONED    = 49;
	case USER_PURGED           = 50;

	case QUESTION_REWORDED  = 51;
	case REEVALUATED        = 52;
	case QUIZ_RULES_CHANGED = 53;

	case RESULTS_RELEASED      = 54;
	case POLICY_CHANGED        = 55;
	case COHORT_CHANGED        = 56;
	case FEEDBACK_SUBMITTED    = 57;
	case ACCOMMODATION_CHANGED = 58;

	case PLAN_CHANGED        = 60;
	case PLAN_ASSIGNED       = 61;
	case PLAN_STATUS_CHANGED = 62;
	case CONSENT_CHANGED     = 63;
	case ATTENDANCE_MARKED   = 64;
	case SALE_RECORDED       = 65;
	case LIVE_PHASE_CHANGED  = 66;

	case OFFER_NOTICE_SENT = 67;

	case RSVP_ANSWERED = 68;

	case UNIT_CREATED   = 69;
	case UNIT_UPDATED   = 70;
	case UNIT_MOVED     = 71;
	case UNIT_REORDERED = 72;
	case UNIT_ARCHIVED  = 73;
	case ROLE_ASSIGNED  = 74;
	case ROLE_REVOKED   = 75;
	case OFFERING_CHANGED   = 76;
	case OFFERING_ENROLLED  = 77;
	case PLACEMENT_CHANGED  = 78;
	case PROMOTION_RUN      = 79;
	case INVITATION_OUTCOME = 80;

	case ORG_DELETED = 81;

	case MEMBER_PLACED    = 82;
	case STEERING_CHANGED = 83;
	case ANSWER_CORRECTED = 84;

	case H5P_LIBRARY_INSTALLED = 85;
	case H5P_LIBRARY_UPDATED   = 86;
	case H5P_LIBRARY_DELETED   = 87;

	case H5P_CONTENT_CREATED  = 88;
	case H5P_CONTENT_UPDATED  = 89;
	case H5P_CONTENT_DELETED  = 90;
	case H5P_CONTENT_UPGRADED = 91;

	case ENROL_REQUESTED       = 92;
	case ENROL_REQUEST_DECIDED = 93;
}
