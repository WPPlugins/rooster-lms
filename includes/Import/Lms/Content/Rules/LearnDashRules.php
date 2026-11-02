<?php

namespace RoosterLMS\Import\Lms\Content\Rules;

use RoosterLMS\Import\Lms\Content\Rules;

defined( 'ABSPATH' ) || exit;

final class LearnDashRules extends Rules {

	private static function remove( string $reason ): array {
		return array(
			'rule'   => 'remove',
			'reason' => $reason,
		);
	}

	public function shortcodes(): array {
		$grid   = array(
			'rule'  => 'shortcode',
			'to'    => 'rooster_lms_courses',
			'attrs' => array(
				'per_page' => 'num',
				'columns'  => 'col',
			),
		);
		$course = array( 'course' => 'course_id' );
		$unwrap = array(
			'rule'   => 'unwrap',
			'reason' => 'visibility_lost',
		);
		return array(
			'ld_course_list'            => $grid,
			'ld_lesson_list'            => $grid,
			'ld_quiz_list'              => $grid,
			'ld_topic_list'             => $grid,
			'course_content'            => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_course_outline',
				'attrs' => $course,
			),
			'ld_course_content'         => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_course_outline',
				'attrs' => $course,
			),
			'ld_profile'                => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_account',
			),
			'ld_course_info'            => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_my_courses',
			),
			'ld_course_progress'        => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_progress',
				'attrs' => $course,
			),
			'learndash_course_progress' => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_progress',
				'attrs' => $course,
			),
			'ld_payment_buttons'        => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_enrol_button',
				'attrs' => $course,
			),
			'learndash_payment_buttons' => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_enrol_button',
				'attrs' => $course,
			),
			'ld_certificate'            => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_my_certificates',
			),
			'ld_registration'           => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_register',
			),
			'ld_login'                  => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_register',
			),
			'learndash_login'           => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_register',
			),
			'student'                   => $unwrap,
			'visitor'                   => $unwrap,
			'course_complete'           => $unwrap,
			'course_inprogress'         => $unwrap,
			'course_notstarted'         => $unwrap,
			'ld_group'                  => $unwrap,
			'ld_video'                  => self::remove( 'lesson_media' ),
			'courseinfo'                => self::remove( 'certificate_only' ),
			'quizinfo'                  => self::remove( 'certificate_only' ),
			'groupinfo'                 => self::remove( 'certificate_only' ),
			'usermeta'                  => self::remove( 'certificate_only' ),
			'ld_user_course_points'     => self::remove( 'no_target' ),
			'user_groups'               => self::remove( 'no_target' ),
			'ld_course_resume'          => self::remove( 'no_target' ),
			'ld_course_expire_status'   => self::remove( 'no_target' ),
			'ld_quiz'                   => self::remove( 'no_target' ),
			'ld_quiz_complete'          => self::remove( 'no_target' ),
			'ld_materials'              => self::remove( 'no_target' ),
			'ld_navigation'             => self::remove( 'no_target' ),
			'ld_infobar'                => self::remove( 'no_target' ),
			'ld_reset_password'         => self::remove( 'no_target' ),
			'ld_propanel'               => self::remove( 'no_target' ),
		);
	}

	public function shortcode_prefixes(): array {
		return array( 'ld_', 'learndash_' );
	}

	public function blocks(): array {
		$grid   = array(
			'rule'  => 'block',
			'to'    => 'rooster-lms/course-grid',
			'attrs' => array(
				'perPage' => 'per_page',
				'columns' => 'col',
			),
		);
		$unwrap = array(
			'rule'   => 'unwrap',
			'reason' => 'visibility_lost',
		);
		return array(
			'learndash/ld-course-list'          => $grid,
			'learndash/ld-lesson-list'          => $grid,
			'learndash/ld-quiz-list'            => $grid,
			'learndash/ld-topic-list'           => $grid,
			'learndash/ld-course-content'       => array(
				'rule'  => 'block',
				'to'    => 'rooster-lms/course-outline',
				'attrs' => array( 'coursePost' => 'course_id' ),
			),
			'learndash/ld-course-progress'      => array(
				'rule'  => 'block',
				'to'    => 'rooster-lms/progress-bar',
				'attrs' => array( 'coursePost' => 'course_id' ),
			),
			'learndash/ld-payment-buttons'      => array(
				'rule'  => 'block',
				'to'    => 'rooster-lms/enrol-button',
				'attrs' => array( 'coursePost' => 'course_id' ),
			),
			'learndash/ld-profile'              => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/account',
			),
			'learndash/ld-course-info'          => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/my-courses',
			),
			'learndash/ld-certificate'          => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/my-certificates',
			),
			'learndash/ld-login'                => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/register',
			),
			'learndash/ld-registration'         => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/register',
			),
			'learndash/ld-student'              => $unwrap,
			'learndash/ld-visitor'              => $unwrap,
			'learndash/ld-course-complete'      => $unwrap,
			'learndash/ld-course-inprogress'    => $unwrap,
			'learndash/ld-course-notstarted'    => $unwrap,
			'learndash/ld-group'                => $unwrap,
			'learndash/ld-courseinfo'           => self::remove( 'certificate_only' ),
			'learndash/ld-quizinfo'             => self::remove( 'certificate_only' ),
			'learndash/ld-groupinfo'            => self::remove( 'certificate_only' ),
			'learndash/ld-usermeta'             => self::remove( 'certificate_only' ),
			'learndash/ld-user-course-points'   => self::remove( 'no_target' ),
			'learndash/ld-user-groups'          => self::remove( 'no_target' ),
			'learndash/ld-course-resume'        => self::remove( 'no_target' ),
			'learndash/ld-course-expire-status' => self::remove( 'no_target' ),
			'learndash/ld-quiz-complete'        => self::remove( 'no_target' ),
			'learndash/ld-materials'            => self::remove( 'no_target' ),
			'learndash/ld-navigation'           => self::remove( 'no_target' ),
			'learndash/ld-infobar'              => self::remove( 'no_target' ),
			'learndash/ld-reset-password'       => self::remove( 'no_target' ),
		);
	}

	public function block_namespaces(): array {
		return array( 'learndash' );
	}

	public function video_shortcodes(): array {
		return array( 'ld_video' );
	}
}
