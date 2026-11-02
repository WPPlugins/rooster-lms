<?php

namespace RoosterLMS\Import\Tutor;

use RoosterLMS\Import\Lms\Content\Rules;
use RoosterLMS\Import\Lms\Content\Rules\TutorRules;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\Signals;

defined( 'ABSPATH' ) || exit;

final class TutorSource extends LmsSource {

	public const ID = 'tutor';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Tutor LMS';
	}

	public function signals(): Signals {
		return new Signals(
			array(
				'tutor'     => 'Tutor LMS',
				'tutor_pro' => 'Tutor LMS Pro',
			),
			array(
				'tutor' => 'tutor_version',
			),
			array(
				'tutor' => '2.0',
			),
			array( 'tutor_version', 'tutor_option', 'tutor_addons_config' ),
			array( 'tutor_quiz_questions', 'tutor_quiz_question_answers', 'tutor_quiz_attempts', 'tutor_quiz_attempt_answers' ),
			array( 'tutor_orders', 'tutor_order_items', 'tutor_customers', 'tutor_coupons', 'tutor_subscriptions', 'tutor_subscription_plans', 'tutor_gradebooks', 'tutor_cb_content_usage', 'tutor_earnings', 'tutor_withdraws' ),
			array(),
			array( 'tutor_quiz_questions.question_settings' ),
			array( 'courses', 'topics', 'tutor_quiz', 'tutor_assignments', 'tutor_enrolled', 'tutor_announcements', 'tutor_zoom_meeting', 'tutor-google-meet', 'course-bundle', 'tutor_certificate', 'lesson_note' ),
			array(),
			array( 'tutor_' )
		);
	}

	protected function step_list(): array {
		return array(
			new Steps\CategoriesStep( $this ),
			new Steps\TagsStep( $this ),
			new Steps\LevelsStep( $this ),
			new Steps\GradeScalesStep( $this ),
			new Steps\CoursesStep( $this ),
			new Steps\CourseContentStep( $this ),
			new Steps\InstructorProfilesStep( $this ),
			new Steps\CurriculumStep( $this ),
			new Steps\LessonsStep( $this ),
			new Steps\QuizzesStep( $this ),
			new Steps\AssignmentsStep( $this ),
			new Steps\LiveSessionsStep( $this ),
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
		return CheckerRows::rows( $this );
	}

	public function inventory_scope(): array {
		return array(
			'post_types'        => array( 'courses', 'topics', 'tutor_quiz', 'tutor_assignments', 'tutor_enrolled', 'tutor_announcements', 'tutor_zoom_meeting', 'tutor-google-meet', 'course-bundle', 'tutor_certificate', 'lesson_note', 'lesson' ),
			'postmeta_prefixes' => array( '_tutor_', 'tutor_', '_video', '_course_duration', '_is_preview', '_content_drip_settings', 'bundle-' ),
			'usermeta_prefixes' => array( '_tutor_', 'tutor_', '_is_tutor_instructor' ),
			'option_prefixes'   => array( 'tutor_' ),
			'table_prefixes'    => array( 'tutor_' ),
			'taxonomies'        => array( 'course-category', 'course-tag' ),
			'comment_types'     => array( 'tutor_q_and_a', 'tutor_course_rating', 'tutor_assignment', 'course_completed' ),
		);
	}

	public function content_rules(): ?Rules {
		return new TutorRules();
	}
}
