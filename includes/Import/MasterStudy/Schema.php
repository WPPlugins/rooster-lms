<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\DbError;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public const SOURCE = 'masterstudy';

	public const COURSE   = 'stm-courses';
	public const LESSON   = 'stm-lessons';
	public const QUIZ     = 'stm-quizzes';
	public const QUESTION = 'stm-questions';
	public const HOTEL    = 'stm-ent-groups';
	public const TAXONOMY = 'stm_lms_course_taxonomy';

	public const USER_COURSES     = 'stm_lms_user_courses';
	public const SECTIONS         = 'stm_lms_curriculum_sections';
	public const MATERIALS        = 'stm_lms_curriculum_materials';
	public const USER_LESSONS     = 'stm_lms_user_lessons';
	public const USER_SCORM       = 'stm_lms_user_course_scorm';
	public const USER_QUIZZES     = 'stm_lms_user_quizzes';
	public const USER_ANSWERS     = 'stm_lms_user_answers';
	public const TEMPLATES        = 'lms_rm_templates';
	public const TEMPLATE_ENTRIES = 'lms_rm_template_entries';
	public const ICL              = 'icl_translations';
	public const ICL_STRINGS      = 'icl_strings';
	public const ICL_STRING_TR    = 'icl_string_translations';

	public const DETECT_TABLES = array(
		self::USER_COURSES,
		self::SECTIONS,
		self::MATERIALS,
		self::USER_LESSONS,
		self::USER_SCORM,
		self::USER_QUIZZES,
		self::USER_ANSWERS,
		self::TEMPLATES,
		self::TEMPLATE_ENTRIES,
	);

	public const OPT_SPECIALTIES       = '_lms_rm_specialties';
	public const OPT_AUDIENCES         = '_lms_rm_audiences';
	public const OPT_LMS_RM_DB         = 'lms_rm_db_version';
	public const OPT_ENROLLER          = 'ms_lms_se_installed_version';
	public const OPT_MS_SETTINGS       = 'stm_lms_settings';
	public const OPT_WPML              = 'icl_sitepress_settings';
	public const OPT_PORTAL_PAGE       = 'lms_rm_portal_page_id';
	public const OPT_COURSE_VISIBILITY = 'lms_rm_course_visibility_enabled';
	public const OPT_STATUS_FIX        = 'lms_rm_progress_status_fix_enabled';

	public const HOTEL_LOGO        = '_company_logo_id';
	public const HOTEL_COLOR       = '_company_brand_color';
	public const HOTEL_DISPLAY     = '_company_display_name';
	public const HOTEL_FOOTER      = '_company_email_footer';
	public const HOTEL_MAX_USERS   = '_company_max_users';
	public const HOTEL_REQUIRED    = '_lms_rm_required_fields';
	public const HOTEL_SPECIALTIES = '_active_specialties';
	public const HOTEL_LOCATIONS   = '_company_locations';
	public const HOTEL_INSTRUCTOR  = '_company_instructor_id';
	public const HOTEL_OWNER       = '_lms_rm_catalogue_owner';

	public const COURSE_AUDIENCES    = '_lms_rm_audiences';
	public const COURSE_SCORM        = 'scorm_package';
	public const COURSE_SORTING      = 'category_sorting';
	public const COURSE_CO_TEACHERS  = 'stm_co_instructors';
	public const COURSE_CO_TEACHER   = 'co_instructor';
	public const COURSE_ACCESS       = 'access_duration';
	public const COURSE_END_TIME     = 'end_time';
	public const COURSE_PREREQ       = 'prerequisites';
	public const COURSE_CURRICULUM   = 'curriculum';
	public const COURSE_PREREQ_LEVEL = 'prerequisite_passing_level';

	public const QUIZ_QUESTIONS        = 'questions';
	public const QUIZ_PASSING          = 'passing_grade';
	public const QUIZ_ATTEMPTS_MODE    = 'quiz_attempts';
	public const QUIZ_ATTEMPTS         = 'attempts';
	public const QUIZ_DURATION         = 'duration';
	public const QUIZ_DURATION_MEASURE = 'duration_measure';
	public const QUIZ_RANDOM_QUESTIONS = 'random_questions';
	public const QUIZ_RANDOM_ANSWERS   = 'random_answers';
	public const QUIZ_RETRY            = 'retry_after_passing';
	public const QUIZ_SHOW_ANSWERS     = 'correct_answer';

	public const QUESTION_TYPE        = 'type';
	public const QUESTION_ANSWERS     = 'answers';
	public const QUESTION_EXPLANATION = 'question_explanation';
	public const QUESTION_EXPLAIN     = 'explain';

	public const TERM_IMAGE = 'course_image';
	public const TERM_ICON  = 'course_icon';
	public const TERM_COLOR = 'course_color';
	public const TERM_ORDER = 'stm_catgrid_order';

	public const USER_COMPANY        = '_lms_rm_company_id';
	public const USER_SPECIALTY      = '_lms_rm_specialty';
	public const USER_LOCATION       = '_lms_rm_location_id';
	public const USER_MANAGER        = '_lms_rm_is_manager';
	public const USER_INSTRUCTOR     = '_lms_rm_is_instructor';
	public const USER_STATUS         = '_lms_rm_status';
	public const USER_ACTIVE_UNTIL   = '_lms_rm_active_until';
	public const USER_LANG           = '_lms_rm_registration_lang';
	public const USER_WELCOME_SENT   = '_lms_rm_welcome_email_sent';
	public const USER_SPECIALTY_SENT = '_lms_rm_specialty_email_sent';
	public const USER_SYLLABUS       = '_lms_rm_syllabus_pending';
	public const USER_SPECIALTY_CHG  = '_lms_rm_specialty_change';

	public const STRING_CONTEXT = 'lms-registration-manager';

	public const LMS_RM_ROLES = array( 'student', 'customer_manager', 'company_instructor' );

	public const PLUGIN_FOLDERS = array(
		'masterstudy-lms-learning-management-system',
		'masterstudy-lms-learning-management-system-pro',
		'lms-registration-manager',
	);

	public const PLUGIN_FILES = array(
		'masterstudy'     => 'masterstudy-lms-learning-management-system/masterstudy-lms-learning-management-system.php',
		'masterstudy_pro' => 'masterstudy-lms-learning-management-system-pro/masterstudy-lms-learning-management-system-pro.php',
		'lms_rm'          => 'lms-registration-manager/lms-registration-manager.php',
		'enroller'        => 'masterstudy-lms-student-enroller/masterstudy-lms-student-enroller.php',
		'wpml'            => 'sitepress-multilingual-cms/sitepress.php',
	);

	public static function table( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . $short;
	}

	public static function exists( string $short ): bool {
		try {
			Db::value( 'SELECT 1 FROM %i LIMIT 1', self::table( $short ) );
			return true;
		} catch ( DbError $e ) {
			if ( 1146 === $e->errno ) {
				return false;
			}
			throw $e;
		}
	}

	public static function element_type( string $name, bool $tax = false ): string {
		return ( $tax ? 'tax_' : 'post_' ) . $name;
	}
}
