<?php

namespace RoosterLMS\Import\Tutor;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public const SOURCE = 'tutor';

	public const COURSE       = 'courses';
	public const TOPIC        = 'topics';
	public const LESSON       = 'lesson';
	public const QUIZ         = 'tutor_quiz';
	public const ASSIGNMENT   = 'tutor_assignments';
	public const ZOOM         = 'tutor_zoom_meeting';
	public const MEET         = 'tutor-google-meet';
	public const ENROLLED     = 'tutor_enrolled';
	public const ANNOUNCEMENT = 'tutor_announcements';
	public const BUNDLE       = 'course-bundle';
	public const CERTIFICATE  = 'tutor_certificate';
	public const NOTE         = 'lesson_note';
	public const CB_LESSON    = 'cb-lesson';

	public const CATEGORY = 'course-category';
	public const TAG      = 'course-tag';

	public const C_QA         = 'tutor_q_and_a';
	public const C_RATING     = 'tutor_course_rating';
	public const C_SUBMISSION = 'tutor_assignment';
	public const C_COMPLETED  = 'course_completed';

	public const OPT_VERSION = 'tutor_version';
	public const OPT_OPTIONS = 'tutor_option';
	public const OPT_ADDONS  = 'tutor_addons_config';

	public const M_SETTINGS       = '_tutor_course_settings';
	public const M_PUBLIC         = '_tutor_is_public_course';
	public const M_SELLING        = 'tutor_course_selling_option';
	public const M_PRICE_TYPE     = '_tutor_course_price_type';
	public const M_PRICE          = 'tutor_course_price';
	public const M_SALE_PRICE     = 'tutor_course_sale_price';
	public const M_PRODUCT        = '_tutor_course_product_id';
	public const M_DURATION       = '_course_duration';
	public const M_LEVEL          = '_tutor_course_level';
	public const M_BENEFITS       = '_tutor_course_benefits';
	public const M_REQUIREMENTS   = '_tutor_course_requirements';
	public const M_AUDIENCE       = '_tutor_course_target_audience';
	public const M_MATERIALS      = '_tutor_course_material_includes';
	public const M_VIDEO          = '_video';
	public const M_ATTACHMENTS    = '_tutor_attachments';
	public const M_PREREQUISITES  = '_tutor_course_prerequisites_ids';
	public const M_ENABLE_QA      = '_tutor_enable_qa';
	public const M_COMING_SOON    = '_tutor_course_enable_coming_soon';
	public const M_CS_THUMBNAIL   = '_tutor_course_coming_soon_thumbnail_id';
	public const M_CS_CURRICULUM  = '_tutor_course_enable_curriculum_preview';
	public const M_CERT_TEMPLATE  = 'tutor_course_certificate_template';
	public const M_IS_PREVIEW     = '_is_preview';
	public const M_DRIP           = '_content_drip_settings';
	public const M_QUIZ_OPTION    = 'tutor_quiz_option';
	public const M_ASSIGN_OPTION  = 'assignment_option';
	public const M_ASSIGN_FILES   = '_tutor_assignment_attachments';
	public const M_ASSIGN_TOTAL   = '_tutor_assignment_total_mark';
	public const M_ASSIGN_PASS    = '_tutor_assignment_pass_mark';
	public const M_ZOOM_DATA      = '_tutor_zm_data';
	public const M_ZOOM_START     = '_tutor_zm_start_datetime';
	public const M_ZOOM_DURATION  = '_tutor_zm_duration';
	public const M_ZOOM_UNIT      = '_tutor_zm_duration_unit';
	public const M_MEET_COURSE    = '_tutor_google_meet_course_id';
	public const M_MEET_START     = '_tutor_google_meet_start_datetime';
	public const M_MEET_END       = '_tutor_google_meet_end_datetime';
	public const M_MEET_URL       = '_tutor_google_meet_meeting_url';
	public const M_MEET_EVENT     = '_tutor_google_meet_event_details';
	public const M_MEET_LINK_ALT  = 'tutor-google-meet-link';
	public const M_MEET_START_ALT = 'tutor-google-meet-start-datetime';
	public const M_MEET_END_ALT   = 'tutor-google-meet-end-datetime';
	public const M_MEET_EVENT_ALT = 'tutor-google-meet-event-details';
	public const M_BUNDLE_COURSES = 'bundle-course-ids';
	public const M_ENROL_ORDER    = '_tutor_enrolled_by_order_id';
	public const M_ENROL_BUNDLE   = '_tutor_bundle_id';
	public const M_ENROL_SUB      = '_tutor_subscription_id';

	public const U_COMPLETED_LESSON = '_tutor_completed_lesson_id_';
	public const U_EXPIRY           = 'tutor_course_enrollment_expiry_date_';
	public const U_WISHLIST         = '_tutor_course_wishlist';
	public const U_INSTRUCTOR       = '_is_tutor_instructor';
	public const U_INSTR_STATUS     = '_tutor_instructor_status';
	public const U_INSTR_COURSE     = '_tutor_instructor_course_id';
	public const U_BIO              = '_tutor_profile_bio';
	public const U_JOB_TITLE        = '_tutor_profile_job_title';
	public const U_PHOTO            = '_tutor_profile_photo';
	public const U_WEBSITE          = '_tutor_profile_website';

	public const CM_RATING    = 'tutor_rating';
	public const CM_FILES     = 'uploaded_attachments';
	public const CM_MARK      = 'assignment_mark';
	public const CM_NOTE      = 'instructor_note';
	public const CM_EVALUATED = 'evaluate_time';

	public const T_QUESTIONS  = 'tutor_quiz_questions';
	public const T_ANSWERS    = 'tutor_quiz_question_answers';
	public const T_ATTEMPTS   = 'tutor_quiz_attempts';
	public const T_ATT_ANSWER = 'tutor_quiz_attempt_answers';
	public const T_ORDERS     = 'tutor_orders';
	public const T_ORDER_ITEM = 'tutor_order_items';
	public const T_CUSTOMERS  = 'tutor_customers';
	public const T_GRADEBOOKS = 'tutor_gradebooks';
	public const T_CB_USAGE   = 'tutor_cb_content_usage';

	public static function item_types(): array {
		return array( self::LESSON, self::QUIZ, self::ASSIGNMENT, self::ZOOM, self::MEET );
	}
}
