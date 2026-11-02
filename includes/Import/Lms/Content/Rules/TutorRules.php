<?php

namespace RoosterLMS\Import\Lms\Content\Rules;

use RoosterLMS\Import\Lms\Content\Rules;

defined( 'ABSPATH' ) || exit;

final class TutorRules extends Rules {

	public function shortcodes(): array {
		return array(
			'tutor_course'                       => array(
				'rule'  => 'shortcode',
				'to'    => 'rooster_lms_courses',
				'attrs' => array(
					'per_page' => 'count',
					'columns'  => 'column_per_row',
				),
			),
			'tutor_dashboard'                    => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_account',
			),
			'tutor_student_dashboard'            => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_account',
			),
			'tutor_student_registration_form'    => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_register',
			),
			'tutor_login'                        => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_register',
			),
			'tutor_instructor_registration_form' => array(
				'rule'   => 'remove',
				'reason' => 'no_instructor_registration',
			),
			'tutor_instructor_list'              => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_persons',
			),
			'tutor_cart'                         => array(
				'rule'   => 'remove',
				'reason' => 'cart_not_imported',
			),
			'tutor_checkout'                     => array(
				'rule'   => 'remove',
				'reason' => 'checkout_not_imported',
			),
			'tutor_course_certificate'           => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_my_certificates',
			),
			'tutor_certificate_verify'           => array(
				'rule' => 'shortcode',
				'to'   => 'rooster_lms_certificate_verify',
			),
		);
	}

	public function shortcode_prefixes(): array {
		return array( 'tutor_' );
	}

	public function blocks(): array {
		return array(
			'tutor-gutenberg/student-registration'    => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/register',
			),
			'tutor-gutenberg/instructor-registration' => array(
				'rule'   => 'remove',
				'reason' => 'no_instructor_registration',
			),
			'tutor-gutenberg/student-dashboard'       => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/account',
			),
			'tutor-gutenberg/instructor-list'         => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/persons',
			),
			'tutor-gutenberg/course-list'             => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/course-grid',
			),
			'tutor/course-list'                       => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/course-grid',
			),
			'tutor/dashboard'                         => array(
				'rule' => 'block',
				'to'   => 'rooster-lms/account',
			),
		);
	}

	public function block_namespaces(): array {
		return array( 'tutor', 'tutor-gutenberg' );
	}

	public function elementor(): array {
		$drop = array(
			'rule'   => 'drop',
			'reason' => 'course_page_part',
		);
		$out  = array(
			'etlms-course-list'     => array(
				'rule' => 'widget',
				'to'   => 'rooster-lms-course-grid',
			),
			'etlms-course-carousel' => array(
				'rule' => 'widget',
				'to'   => 'rooster-lms-course-grid',
			),
		);
		foreach ( array( 'etlms-course-title', 'etlms-course-author', 'etlms-course-categories', 'etlms-course-rating', 'etlms-course-thumbnail', 'etlms-course-price', 'etlms-course-enroll-box', 'etlms-course-benefits', 'etlms-course-requirements', 'etlms-course-target-audience', 'etlms-course-material-includes', 'etlms-course-content', 'etlms-course-curriculum', 'etlms-course-instructors', 'etlms-course-reviews', 'etlms-course-status', 'etlms-course-share', 'etlms-course-level', 'etlms-course-duration', 'etlms-course-last-update', 'etlms-course-total-enrolled', 'etlms-course-wishlist', 'etlms-course-tags' ) as $widget ) {
			$out[ $widget ] = $drop;
		}
		return $out;
	}

	public function elementor_prefixes(): array {
		return array( 'etlms-', 'tutor-' );
	}
}
