<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

enum TextObject: int {
	case SECTION  = 1;
	case ORG      = 2;
	case LOCATION = 3;
	case JOB_ROLE = 4;
	case AUDIENCE = 5;
	case TEMPLATE = 6;
	case LIVE_SESSION = 7;
	case VENUE             = 8;
	case MATERIAL          = 9;
	case REGISTRATION_FORM = 10;
	case ANNOUNCEMENT = 11;
	case MESSAGE = 12;
	case INVITATION = 13;
	case PLAN = 14;
	case PERIOD    = 15;
	case PROGRAMME = 16;
	case STAGE     = 17;
	case SUBJECT   = 18;
	case PERSON            = 19;
	case PERSON_GROUP      = 20;
	case PERSON_ROLE       = 21;
	case PERSON_TAG        = 22;
	case PERSON_FILE       = 23;
	case PERSON_LINK       = 24;
	case PERSON_GROUP_TYPE = 25;
	case FAQ          = 26;
	case FAQ_GROUP    = 27;
	case COURSE       = 28;
	case COURSE_POINT = 29;
	case LEVEL        = 30;
	case BADGE        = 31;
	case COURSE_FILE  = 32;
	case GRADE_SCALE  = 33;
	case GRADE_BAND   = 34;
	case SKILL = 35;
	case APPOINTMENT_TYPE = 36;
}
