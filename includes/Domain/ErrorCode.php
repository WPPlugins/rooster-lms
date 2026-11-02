<?php

namespace RoosterLMS\Domain;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ErrorCode: string {
	case NOT_FOUND          = 'rooster_lms_not_found';
	case INVALID            = 'rooster_lms_invalid';
	case FORBIDDEN          = 'rooster_lms_forbidden';
	case PROTECTED_ACCOUNT  = 'rooster_lms_protected_account';
	case SLUG_TAKEN         = 'rooster_lms_slug_taken';
	case ORG_NOT_ACTIVE     = 'rooster_lms_org_not_active';
	case MEMBER_ELSEWHERE   = 'rooster_lms_member_elsewhere';
	case NOT_A_MEMBER       = 'rooster_lms_not_a_member';
	case NOT_IN_CATALOGUE   = 'rooster_lms_not_in_catalogue';
	case COURSE_NOT_ACTIVE  = 'rooster_lms_course_not_active';
	case NOT_OPEN           = 'rooster_lms_not_open';
	case NOT_ENROLLED       = 'rooster_lms_not_enrolled';
	case LOCKED             = 'rooster_lms_locked';
	case DB                 = 'rooster_lms_db_error';
	case NEEDS_CONFIRMATION = 'rooster_lms_needs_confirmation';
	case FILE_REJECTED      = 'rooster_lms_file_rejected';
	case RUN_STATE          = 'rooster_lms_run_state';

	case ATTEMPTS_EXHAUSTED = 'rooster_lms_attempts_exhausted';
	case ALREADY_PASSED     = 'rooster_lms_already_passed';
	case ATTEMPT_CLOSED     = 'rooster_lms_attempt_closed';
	case STALE_PREVIEW      = 'rooster_lms_stale_preview';

	case WINDOW_NOT_OPEN      = 'rooster_lms_window_not_open';
	case WINDOW_CLOSED        = 'rooster_lms_window_closed';
	case QUESTION_CLOSED      = 'rooster_lms_question_closed';
	case NOT_CURRENT_QUESTION = 'rooster_lms_not_current_question';
	case POLICY_LOCKED        = 'rooster_lms_policy_locked';
	case DUPLICATE            = 'rooster_lms_duplicate';

	case EXTERNAL_ID_TAKEN = 'rooster_lms_external_id_taken';

	case PROVIDER_FAILED = 'rooster_lms_provider_failed';

	case FULL = 'rooster_lms_full';

	case IN_USE = 'in_use';

	case NOT_STEERING = 'rooster_lms_not_steering';

	case CONFLICT       = 'rooster_lms_conflict';
	case INVALID_TARGET = 'rooster_lms_invalid_target';

	public function http_status(): int {
		return match ( $this ) {
			self::NOT_FOUND => 404,
			self::INVALID => 400,
			self::FORBIDDEN, self::PROTECTED_ACCOUNT, self::NOT_OPEN, self::NOT_ENROLLED, self::LOCKED, self::POLICY_LOCKED => 403,
			self::SLUG_TAKEN, self::ORG_NOT_ACTIVE, self::MEMBER_ELSEWHERE, self::NOT_A_MEMBER, self::NOT_IN_CATALOGUE, self::COURSE_NOT_ACTIVE,
			self::NEEDS_CONFIRMATION, self::RUN_STATE, self::ATTEMPTS_EXHAUSTED, self::ALREADY_PASSED, self::ATTEMPT_CLOSED, self::STALE_PREVIEW,
			self::WINDOW_NOT_OPEN, self::WINDOW_CLOSED, self::QUESTION_CLOSED, self::NOT_CURRENT_QUESTION, self::DUPLICATE, self::EXTERNAL_ID_TAKEN, self::FULL, self::IN_USE, self::NOT_STEERING, self::CONFLICT => 409,
			self::FILE_REJECTED, self::INVALID_TARGET => 422,
			self::DB => 500,
			self::PROVIDER_FAILED => 502,
		};
	}

	public function message(): string {
		return match ( $this ) {
			self::NOT_FOUND => __( 'Not found.', 'rooster-lms' ),
			self::INVALID => __( 'The request is not valid.', 'rooster-lms' ),
			self::FORBIDDEN => __( 'You are not allowed to do that.', 'rooster-lms' ),
			self::PROTECTED_ACCOUNT => __( 'This account cannot be managed from an organisation.', 'rooster-lms' ),
			self::SLUG_TAKEN => __( 'That slug is already in use.', 'rooster-lms' ),
			self::ORG_NOT_ACTIVE => __( 'The organisation is not active.', 'rooster-lms' ),
			self::MEMBER_ELSEWHERE => __( 'This person already belongs to another organisation.', 'rooster-lms' ),
			self::NOT_A_MEMBER => __( 'This person is not a learner of the organisation.', 'rooster-lms' ),
			self::NOT_IN_CATALOGUE => __( 'The course is not in the organisation\'s catalogue.', 'rooster-lms' ),
			self::COURSE_NOT_ACTIVE => __( 'The course is not available.', 'rooster-lms' ),
			self::NOT_OPEN => __( 'This course is not open for enrolment.', 'rooster-lms' ),
			self::NOT_ENROLLED => __( 'You are not enrolled in this course.', 'rooster-lms' ),
			self::LOCKED => __( 'This item is locked.', 'rooster-lms' ),
			self::DB => __( 'A database error occurred. Please try again.', 'rooster-lms' ),
			self::NEEDS_CONFIRMATION => __( 'This change removes many course assignments. Confirm it to continue.', 'rooster-lms' ),
			self::FILE_REJECTED => __( 'The file cannot be used.', 'rooster-lms' ),
			self::RUN_STATE => __( 'Another run is in progress, or this run cannot do that now.', 'rooster-lms' ),
			self::ATTEMPTS_EXHAUSTED => __( 'You have used all your attempts at this quiz.', 'rooster-lms' ),
			self::ALREADY_PASSED => __( 'You have already passed this quiz.', 'rooster-lms' ),
			self::ATTEMPT_CLOSED => __( 'This attempt is closed.', 'rooster-lms' ),
			self::STALE_PREVIEW => __( 'The questions changed after this preview. Preview the regrade again.', 'rooster-lms' ),
			self::WINDOW_NOT_OPEN => __( 'This exam is not open yet.', 'rooster-lms' ),
			self::WINDOW_CLOSED => __( 'This exam is closed.', 'rooster-lms' ),
			self::QUESTION_CLOSED => __( 'This question is closed.', 'rooster-lms' ),
			self::NOT_CURRENT_QUESTION => __( 'This is not the current question.', 'rooster-lms' ),
			self::POLICY_LOCKED => __( 'This setting is locked by the site.', 'rooster-lms' ),
			self::DUPLICATE => __( 'You have already answered this.', 'rooster-lms' ),
			self::EXTERNAL_ID_TAKEN => __( 'That business ID is already used by another organisation.', 'rooster-lms' ),
			self::PROVIDER_FAILED => __( 'The meeting service could not save the meeting. Please try again.', 'rooster-lms' ),
			self::FULL => __( 'No places are left.', 'rooster-lms' ),
			self::IN_USE => __( 'It is still in use, so it was not deleted.', 'rooster-lms' ),
			self::NOT_STEERING => __( 'Another organisation runs this learner\'s current cycle of the course. Your organisation can start the next one once it is completed.', 'rooster-lms' ),
			self::CONFLICT => __( 'Someone else changed this since you opened it. Reload to see the changes.', 'rooster-lms' ),
			self::INVALID_TARGET => __( 'Persons cannot be shown there.', 'rooster-lms' ),
		};
	}
}
