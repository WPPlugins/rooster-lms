<?php

namespace RoosterLMS\Import\LearnDash;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\Lms\Checker;
use RoosterLMS\Import\Lms\Content\Rules;
use RoosterLMS\Import\Lms\Content\Rules\LearnDashRules;
use RoosterLMS\Import\Lms\LmsSource;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\Signals;

defined( 'ABSPATH' ) || exit;

final class LearnDashSource extends LmsSource {

	public const ID = 'learndash';

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'LearnDash LMS';
	}

	public function signals(): Signals {
		return new Signals(
			array(
				'learndash' => 'LearnDash LMS',
			),
			array(
				'learndash' => 'learndash_data_settings.current_version',
			),
			array(
				'learndash' => '4.0',
			),
			array( 'learndash_data_settings', 'learndash_settings_courses_management_display', 'learndash_settings_courses_taxonomies' ),
			array( 'learndash_user_activity', 'learndash_user_activity_meta' ),
			array( 'ld_course_time_spent', 'ld_time_entries', 'ld_quiz_entries', 'ld_achievements' ),
			array(
				'pro_quiz_master'        => array( 'learndash_pro_quiz_master', 'wp_pro_quiz_master', 'pro_quiz_master' ),
				'pro_quiz_question'      => array( 'learndash_pro_quiz_question', 'wp_pro_quiz_question', 'pro_quiz_question' ),
				'pro_quiz_statistic_ref' => array( 'learndash_pro_quiz_statistic_ref', 'wp_pro_quiz_statistic_ref', 'pro_quiz_statistic_ref' ),
				'pro_quiz_statistic'     => array( 'learndash_pro_quiz_statistic', 'wp_pro_quiz_statistic', 'pro_quiz_statistic' ),
				'pro_quiz_category'      => array( 'learndash_pro_quiz_category', 'wp_pro_quiz_category', 'pro_quiz_category' ),
			),
			array( 'learndash_pro_quiz_statistic_ref.quiz_post_id' ),
			array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz', 'sfwd-question', 'sfwd-certificates', 'sfwd-assignment', 'sfwd-essays', 'sfwd-transactions', 'groups' ),
			array(
				'woocommerce'     => 'LearnDash LMS - WooCommerce Integration',
				'propanel'        => 'LearnDash LMS - ProPanel',
				'notifications'   => 'LearnDash LMS - Notifications',
				'instructor_role' => 'Instructor Role for LearnDash',
				'uncanny_groups'  => 'Uncanny Groups for LearnDash',
				'uncanny_toolkit' => 'Uncanny Toolkit for LearnDash',
				'uncanny_ceu'     => 'Uncanny CEUs',
				'buddyboss'       => 'BuddyBoss Platform',
			),
			array( 'learndash_', 'wp_pro_quiz_', 'pro_quiz_', 'ld_' )
		);
	}

	protected function step_list(): array {
		return array(
			new Steps\CategoriesStep( $this ),
			new Steps\TagsStep( $this ),
			new Steps\CoursesStep( $this ),
			new Steps\CourseContentStep( $this ),
			new Steps\CurriculumStep( $this ),
			new Steps\LessonsStep( $this ),
			new Steps\QuizzesStep( $this ),
			new Steps\AssignmentsStep( $this ),
			new Steps\PrerequisitesStep( $this ),
			new Steps\CertificateTemplatesStep( $this ),
			new Steps\GroupsStep( $this ),
			new Steps\GrantsStep( $this ),
			new Steps\ProgressStep( $this ),
			new Steps\AttemptsStep( $this ),
			new Steps\SubmissionsStep( $this ),
			new Steps\CertificatesStep( $this ),
			new Steps\ReviewsStep( $this ),
			new Steps\DiscussionsStep( $this ),
			new Steps\PointsStep( $this ),
			new Steps\PlansStep( $this ),
			new Steps\OrdersArchiveStep( $this ),
			new Steps\SalesStep( $this ),
			new Steps\ContentStep( $this ),
			new Steps\FinaliseStep( $this ),
		);
	}

	public function checker_rows(): array {
		global $wpdb;
		$site    = LdSite::get();
		$options = self::options( array() );
		$ledger  = static fn( string $type ): int => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s', Db::table( 'import_map' ), self::ID, $type );
		$info    = static fn( string $check, int $n ): array => array(
			'check'    => $check,
			'expected' => $n,
			'actual'   => $n,
			'ok'       => 'warn',
		);
		$steps   = count( $site->lesson_groups( $options ) ) + count( $site->quiz_groups( $options ) );
		$rows    = array(
			Checker::row( 'learndash:courses', count( $site->course_groups( $options ) ), $ledger( 'course' ) ),
			Checker::row( 'learndash:curricula', count( $site->course_groups( $options ) ), $ledger( 'curr' ) ),
			Checker::row( 'learndash:units', $steps, $ledger( 'unit' ) ),
			Checker::row( 'learndash:quizzes', count( $site->quiz_groups( $options ) ), $ledger( 'quiz' ) ),
			Checker::row( 'learndash:groups', count( $site->groups_all( $options ) ), $ledger( 'group' ) + $ledger( 'gunit' ) ),
			Checker::row( 'learndash:certificate_templates', (int) Db::value( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft')", $wpdb->posts, LdSite::CERTIFICATE ), $ledger( 'cert' ) ),
		);
		$ref     = $site->pro( 'statistic_ref' );
		if ( '' !== $ref ) {
			$rows[] = $info( 'learndash:attempts_source', RawReader::count( $ref ) );
			$rows[] = $info( 'learndash:attempts_imported', $ledger( 'sr' ) );
		}
		$shared = (int) Db::value( 'SELECT COUNT(*) FROM (SELECT unit_id FROM %i WHERE state = 1 GROUP BY unit_id HAVING COUNT(DISTINCT course_id) > 1) x', Db::table( 'items' ) );
		$rows[] = $info( 'learndash:shared_steps', $shared );
		foreach ( array( 'graded', 'not_graded' ) as $state ) {
			$rows[] = $info( 'learndash:essays_' . $state, (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status = %s', $wpdb->posts, LdSite::ESSAY, $state ) );
		}
		$rows[] = $info( 'learndash:group_memberships', array_sum( array_map( 'count', $site->group_members( 'users' ) ) ) );
		$rows[] = $info( 'learndash:grants', $ledger( 'grant' ) );
		$rows[] = $info( 'learndash:archived', (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s', Db::table( 'import_archive' ), self::ID ) );
		return array_values( $rows );
	}

	public function inventory_scope(): array {
		return array(
			'post_types'        => array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz', 'sfwd-question', 'sfwd-certificates', 'sfwd-assignment', 'sfwd-essays', 'sfwd-transactions', 'groups' ),
			'postmeta_prefixes' => array( '_sfwd-', 'course_', 'ld_', 'learndash_', '_ld_', 'lesson_', 'quiz_' ),
			'usermeta_prefixes' => array( 'course_', 'learndash_', '_sfwd-', 'completed_' ),
			'option_prefixes'   => array( 'learndash', 'sfwd_', 'ld_' ),
			'table_prefixes'    => array( 'learndash_', 'wp_pro_quiz_', 'pro_quiz_', 'ld_' ),
			'taxonomies'        => array( 'ld_course_category', 'ld_course_tag', 'ld_lesson_category', 'ld_lesson_tag', 'ld_topic_category', 'ld_topic_tag', 'ld_quiz_category', 'ld_question_category' ),
			'comment_types'     => array( 'ld_review' ),
		);
	}

	public function content_rules(): ?Rules {
		return new LearnDashRules();
	}
}
