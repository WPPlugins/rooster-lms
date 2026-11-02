<?php

namespace RoosterLMS\Import\LearnPress;

use RoosterLMS\Import\Lms\Content\Rules;
use RoosterLMS\Import\Lms\Content\Rules\LearnPressRules;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\Signals;

defined( 'ABSPATH' ) || exit;

final class LearnPressSource extends LmsSource {

	public const ID = 'learnpress';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'LearnPress';
	}

	public function signals(): Signals {
		return new Signals(
			array(
				'learnpress' => 'LearnPress',
			),
			array(
				'learnpress'    => 'learnpress_version',
				'learnpress_db' => 'learnpress_db_version',
			),
			array(
				'learnpress' => '4.2',
			),
			array( 'learnpress_version', 'learnpress_db_version', 'learn_press_check_tables' ),
			array( 'learnpress_sections', 'learnpress_section_items', 'learnpress_user_items', 'learnpress_user_itemmeta', 'learnpress_user_item_results', 'learnpress_quiz_questions', 'learnpress_question_answers', 'learnpress_question_answermeta', 'learnpress_order_items', 'learnpress_order_itemmeta' ),
			array( 'learnpress_files' ),
			array(),
			array( 'learnpress_question_answers.title', 'learnpress_sections.section_description', 'learnpress_order_items.item_id' ),
			array( 'lp_course', 'lp_lesson', 'lp_quiz', 'lp_question', 'lp_order', 'lp_assignment', 'lp_cert', 'lp_announcements', 'lp_package', 'lp_collection', 'lp_coupon' ),
			array(
				'course_review' => 'LearnPress - Course Review',
				'wishlist'      => 'LearnPress - Wishlist',
				'prerequisites' => 'LearnPress - Prerequisites Courses',
				'content_drip'  => 'LearnPress - Content Drip',
				'certificates'  => 'LearnPress - Certificates',
				'assignments'   => 'LearnPress - Assignments',
				'co_instructor' => 'LearnPress - Co-Instructors',
				'coming_soon'   => 'LearnPress - Coming Soon Courses',
				'announcements' => 'LearnPress - Announcements',
				'upsell'        => 'LearnPress - Upsell',
				'collections'   => 'LearnPress - Collections',
				'h5p'           => 'LearnPress - H5P Content',
				'gradebook'     => 'LearnPress - Gradebook',
				'woo_payment'   => 'LearnPress - WooCommerce Payment Methods Integration',
			),
			array( 'learnpress_' )
		);
	}

	protected function step_list(): array {
		return array(
			new Steps\CategoriesStep( $this ),
			new Steps\TagsStep( $this ),
			new Steps\LevelsStep( $this ),
			new Steps\CoursesStep( $this ),
			new Steps\CourseContentStep( $this ),
			new Steps\InstructorProfilesStep( $this ),
			new Steps\CurriculumStep( $this ),
			new Steps\LessonsStep( $this ),
			new Steps\QuizzesStep( $this ),
			new Steps\AssignmentsStep( $this ),
			new Steps\PrerequisitesStep( $this ),
			new Steps\CertificateTemplatesStep( $this ),
			new Steps\GrantsStep( $this ),
			new Steps\ProgressStep( $this ),
			new Steps\AttemptsStep( $this ),
			new Steps\SubmissionsStep( $this ),
			new Steps\CertificatesStep( $this ),
			new Steps\ReviewsStep( $this ),
			new Steps\DiscussionsStep( $this ),
			new Steps\AnnouncementsStep( $this ),
			new Steps\WishlistStep( $this ),
			new Steps\PlansStep( $this ),
			new Steps\OrdersArchiveStep( $this ),
			new Steps\SalesStep( $this ),
			new Steps\ContentStep( $this ),
			new Steps\FinaliseStep( $this ),
		);
	}

	public function checker_rows(): array {
		return CheckerRows::rows();
	}

	public function inventory_scope(): array {
		return array(
			'post_types'        => array( 'lp_course', 'lp_lesson', 'lp_quiz', 'lp_question', 'lp_order', 'lp_assignment', 'lp_cert', 'lp_announcements', 'lp_package', 'lp_collection', 'lp_coupon' ),
			'postmeta_prefixes' => array( '_lp_', '_lpr_', 'lp_' ),
			'usermeta_prefixes' => array( '_lp_', '_lpr_', 'lp_', '_requested_become_teacher' ),
			'option_prefixes'   => array( 'learn_press', 'learnpress', 'lp_' ),
			'table_prefixes'    => array( 'learnpress_' ),
			'taxonomies'        => array( 'course_category', 'course_tag' ),
			'comment_types'     => array( Steps\ReviewsStep::COMMENT_TYPE ),
		);
	}

	public function content_rules(): ?Rules {
		return new LearnPressRules();
	}
}
