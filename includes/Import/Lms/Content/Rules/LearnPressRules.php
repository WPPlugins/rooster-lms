<?php

namespace RoosterLMS\Import\Lms\Content\Rules;

use RoosterLMS\Import\Lms\Content\Rules;

defined( 'ABSPATH' ) || exit;

final class LearnPressRules extends Rules {

	public function shortcodes(): array {
		$grid = static fn( string $order ): array => array(
			'rule'  => 'shortcode',
			'to'    => 'rooster_lms_courses',
			'attrs' => array( 'per_page' => 'limit' ),
			'fixed' => array( 'orderby' => $order ),
		);
		return array(
			'learn_press_profile'             => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_account',
			),
			'learn_press_courses'             => $grid( 'newest' ),
			'learn_press_list_courses'        => $grid( 'newest' ),
			'learn_press_recent_courses'      => $grid( 'newest' ),
			'learn_press_popular_courses'     => $grid( 'popularity' ),
			'learn_press_featured_courses'    => $grid( 'newest' ),
			'learn_press_button_enroll'       => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_enrol_button',
				'attrs' => array( 'course' => 'id' ),
			),
			'learn_press_button_purchase'     => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_enrol_button',
				'attrs' => array( 'course' => 'id' ),
			),
			'learn_press_button_course'       => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_enrol_button',
				'attrs' => array( 'course' => 'id' ),
			),
			'learn_press_course_curriculum'   => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_course_outline',
				'attrs' => array( 'course' => 'id' ),
			),
			'learn_press_checkout'            => array(
				'rule'   => 'remove',
				'reason' => 'checkout_not_imported',
			),
			'learn_press_order_received'      => array(
				'rule'   => 'remove',
				'reason' => 'checkout_not_imported',
			),
			'learn_press_confirm_order'       => array(
				'rule'   => 'remove',
				'reason' => 'checkout_not_imported',
			),
			'learn_press_become_teacher_form' => array(
				'rule'   => 'remove',
				'reason' => 'no_teacher_requests',
			),
		);
	}

	public function shortcode_prefixes(): array {
		return array( 'learn_press_', 'learnpress_' );
	}

	public function blocks(): array {
		return array(
			'learnpress/archive-course'    => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/course-grid',
			),
			'learnpress/list-courses'      => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/course-grid',
			),
			'learnpress/course-curriculum' => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/course-outline',
			),
			'learnpress/course-button'     => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/enrol-button',
			),
			'learnpress/user-profile'      => array(
				'rule'   => 'remove',
				'reason' => 'profile_is_account_page',
			),
			'learnpress/checkout'          => array(
				'rule'   => 'remove',
				'reason' => 'checkout_not_imported',
			),
		);
	}

	public function block_namespaces(): array {
		return array( 'learnpress' );
	}
}
