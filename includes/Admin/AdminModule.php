<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Content\PostTypes;

defined( 'ABSPATH' ) || exit;

final class AdminModule {

	public const PARENT = 'edit.php?post_type=' . PostTypes::COURSE;

	public const ORGS_SLUG = 'rooster-lms-orgs';

	public const UNITS_SLUG = 'rooster-lms-units';

	public const LEVELS_SLUG = 'rooster-lms-levels';

	public const UNIT_ROLES_SLUG = 'rooster-lms-unit-roles';

	public const SEAT_POOLS_SLUG = 'rooster-lms-seat-pools';

	public const OFFERINGS_SLUG = 'rooster-lms-offerings';

	public const COHORTS_SLUG = 'rooster-lms-cohorts';

	public const STRUCTURE_SLUGS = array(
		self::UNITS_SLUG,
		self::LEVELS_SLUG,
		self::UNIT_ROLES_SLUG,
		self::SEAT_POOLS_SLUG,
		self::OFFERINGS_SLUG,
		self::COHORTS_SLUG,
	);

	public const JOB_ROLES_SLUG = 'rooster-lms-job-roles';

	public const AUDIENCES_SLUG = 'rooster-lms-audiences';

	public const TEMPLATES_SLUG = 'rooster-lms-access-templates';

	public const BULK_SLUG = 'rooster-lms-bulk-enrol';

	public const REPORT_SLUG = 'rooster-lms-org-progress';

	public const FAVOURITES_SLUG = 'rooster-lms-favourites-ratings';

	public const CATEGORIES_SLUG = 'rooster-lms-categories';

	public const NOTIFICATIONS_SLUG = 'rooster-lms-notifications';

	public const IMPORT_SLUG = 'rooster-lms-import';

	public const ATTEMPTS_SLUG = 'rooster-lms-attempts';

	public const REGRADE_SLUG = 'rooster-lms-regrade';

	public const VERSIONS_SLUG = 'rooster-lms-versions';

	public const REEVALUATE_SLUG = 'rooster-lms-reevaluate';

	public const GRADING_SLUG = 'rooster-lms-grading';

	public const CERTIFICATES_SLUG = 'rooster-lms-certificates';

	public const CERT_TEMPLATES_SLUG = 'rooster-lms-certificate-templates';

	public const PRIVACY_SLUG = 'rooster-lms-privacy';

	public const RELEASE_SLUG = 'rooster-lms-release';

	public const TIMING_SLUG = 'rooster-lms-timing';

	public const ANSWERS_SLUG = 'rooster-lms-quiz-answers';

	public const FEEDBACK_FORMS_SLUG = 'rooster-lms-feedback-forms';

	public const FEEDBACK_REPORT_SLUG = 'rooster-lms-feedback-report';

	public const SETTINGS_SLUG = 'rooster-lms-settings';

	public const LIVE_SLUG = 'rooster-lms-live';

	public const QUIZZES_SLUG = 'rooster-lms-quizzes';

	public const ASSIGNMENTS_SLUG = 'rooster-lms-assignments';

	public const H5P_SLUG = \RoosterLMS\H5P\Admin\ContentsPage::SLUG;

	public const LESSONS_SLUG = Lessons\LessonsPage::SLUG;

	public const PAGES = array(
		self::LIVE_SLUG,
		self::ORGS_SLUG,
		self::UNITS_SLUG,
		self::LEVELS_SLUG,
		self::UNIT_ROLES_SLUG,
		self::SEAT_POOLS_SLUG,
		self::OFFERINGS_SLUG,
		self::COHORTS_SLUG,
		self::JOB_ROLES_SLUG,
		self::AUDIENCES_SLUG,
		self::TEMPLATES_SLUG,
		self::BULK_SLUG,
		self::REPORT_SLUG,
		self::FAVOURITES_SLUG,
		self::CATEGORIES_SLUG,
		self::NOTIFICATIONS_SLUG,
		self::IMPORT_SLUG,
		self::ATTEMPTS_SLUG,
		self::VERSIONS_SLUG,
		self::REGRADE_SLUG,
		self::REEVALUATE_SLUG,
		self::GRADING_SLUG,
		self::RELEASE_SLUG,
		self::TIMING_SLUG,
		self::ANSWERS_SLUG,
		self::CERTIFICATES_SLUG,
		self::CERT_TEMPLATES_SLUG,
		self::FEEDBACK_FORMS_SLUG,
		self::FEEDBACK_REPORT_SLUG,
		self::PRIVACY_SLUG,
		self::SETTINGS_SLUG,
		MA\FaqPage::SLUG,
		MA\LookupsPage::SLUG,
		MA\CommunityPage::SLUG,
		MA\PointsPage::SLUG,
		MA\GradeScalesPage::SLUG,
		MA\BanksPage::SLUG,
		MA\GradebookPage::SLUG,
		self::QUIZZES_SLUG,
		self::ASSIGNMENTS_SLUG,
		self::LESSONS_SLUG,
		self::H5P_SLUG,
		Reports\ReportsPage::SLUG,
		Skills\SkillsPage::SLUG,
	);

	public const ORGS_CAP = 'rooster_lms_manage_orgs';

	public const REPORT_CAP = 'rooster_lms_view_all_reports';

	public const CATEGORIES_CAP = 'manage_rooster_lms_categories';

	public const SETTINGS_CAP = 'rooster_lms_manage_settings';

	public const IMPORT_CAP = 'rooster_lms_import';

	private static bool $registered = false;

	public static function handler_pages(): array {
		return array(
			new JobRolesPage(),
			new AudiencesPage(),
			new TemplatesPage(),
			new NotificationsPage(),
			new BulkEnrolPage(),
			new ImportPage(),
			new RunView(),
			new ReportPage(),
			new RegradePage(),
			new GradingPage(),
			new ReevaluatePage(),
			new CertificatesPage(),
			new CertificateTemplatesPage(),
			new PrivacyPage(),
			new \RoosterLMS\H5P\Admin\ContentsPage(),
			new \RoosterLMS\Admin\Lists\ListExports(),
			new \RoosterLMS\Admin\Questions\ImportScreen(),
			new \RoosterLMS\H5P\Admin\SettingsCards(),
			new OrgAssessments(),
			new ReleasePage(),
			new FeedbackFormsPage(),
			new Questions\AllQuestions(),
			new AnswersPage(),
			new LivePage(),
			new Invitations\InvitationsTab(),
			new OrgLifecycle(),
			new Structure\UnitsPage(),
			new Structure\LevelsPage(),
			new Structure\UnitRolesPage(),
			new Structure\SeatPoolsPage(),
			new Structure\OfferingsPage(),
			new Structure\CohortsPage(),
			new MA\FaqPage(),
			new MA\LookupsPage(),
			new MA\CommunityPage(),
			new MA\PointsPage(),
			new MA\GradeScalesPage(),
			new MA\BanksPage(),
			new MA\GradebookPage(),
			new Assignments\AssignmentsPage(),
			new Reports\ReportsPage(),
			new Skills\SkillsPage(),
		);
	}

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		$handlers    = new OrgHandlers();
		$box         = new CurriculumMetaBox();
		$quiz_box    = new QuizMetaBox();
		$courses_box = new UnitCoursesBox();

		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( Questions\QuestionsPage::class, 'enqueue' ), 20 );
		add_action( 'admin_enqueue_scripts', array( \RoosterLMS\H5P\Admin\ContentsPage::class, 'enqueue' ), 20 );
		add_action( 'pre_get_posts', array( CertificateTemplatesPage::class, 'redirect_core_list' ), 20 );
		( new CoreList() )->register();
		foreach ( OrgHandlers::ACTIONS as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $handlers, $method ) );
		}
		foreach ( self::handler_pages() as $page ) {
			foreach ( $page::ACTIONS as $action => $method ) {
				add_action( 'admin_post_' . $action, array( $page, $method ) );
			}
		}
		add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( $box, 'add' ), 10, 0 );
		add_action( 'save_post_' . PostTypes::COURSE, array( $box, 'save' ), 20, 1 );
		$instructors = new InstructorsBox();
		add_action( 'add_meta_boxes_' . PostTypes::COURSE, array( $instructors, 'add' ), 10, 0 );
		add_action( 'save_post_' . PostTypes::COURSE, array( $instructors, 'save' ), 21, 1 );
		add_filter( 'redirect_post_location', array( $box, 'redirect_location' ), 10, 2 );
		add_action( 'add_meta_boxes_' . PostTypes::QUIZ, array( $quiz_box, 'add' ), 10, 0 );
		add_action( 'save_post_' . PostTypes::QUIZ, array( $quiz_box, 'save' ), 25, 1 );
		add_filter( 'redirect_post_location', array( $quiz_box, 'redirect_location' ), 10, 2 );
		add_action( 'add_meta_boxes_' . PostTypes::LESSON, array( $courses_box, 'add' ), 10, 0 );
		( new ArchiveBox() )->register();
		add_action( 'save_post_' . PostTypes::LESSON, array( $courses_box, 'save' ), 25, 1 );
		add_action( 'save_post_' . PostTypes::QUIZ, array( $courses_box, 'save' ), 26, 1 );
		add_filter( 'redirect_post_location', array( $courses_box, 'redirect_location' ), 10, 2 );
		add_action( 'enqueue_block_editor_assets', array( $courses_box, 'enqueue_editor' ) );
		add_action( 'enqueue_block_editor_assets', array( new CurriculumEditor(), 'enqueue' ) );
		add_action( 'admin_notices', array( new Notices(), 'render' ) );
		add_action( CurriculumMetaBox::ACTIONS_HOOK, array( new LiveCourseBox(), 'render' ), 5, 1 );
		add_action( 'admin_enqueue_scripts', array( LiveCourseBox::class, 'enqueue' ) );
		( new Connections\ConnectionsModule() )->register();
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'current_screen', array( OrgsPage::class, 'load' ) );

		( new Home\HomeModule() )->register();
		( new NoticeFilter() )->register();
		( new PostLanguageLinks() )->register();
		( new \RoosterLMS\Blocks\LanguageUrls() )->register_admin();
		( new CategoryTreePage() )->register();
		( new TermFields() )->register();
		CategoryFeedback::register();
		( new SettingsPage() )->register();
		( new CourseListColumns() )->register();
		( new ListOrder() )->register();
		( new MA\MasModule() )->register();
		( new Quizzes\QuizzesPage() )->register();
		( new Lessons\LessonsPage() )->register();
		( new Courses\CoursesPage() )->register();
		( new CourseLearners\CourseLearnersPage() )->register();
		( new Reports\ReportsPage() )->register();
		add_action( 'admin_enqueue_scripts', array( Skills\SkillsPage::class, 'enqueue' ), 20 );
	}

	public static function menu_pages(): array {
		return array(
			self::LIVE_SLUG            => array( __( 'Live sessions', 'rooster-lms' ), __( 'Live sessions', 'rooster-lms' ), \RoosterLMS\Live\Visibility::SCREEN_CAP, LivePage::class ),
			self::ORGS_SLUG            => array( __( 'Organisations', 'rooster-lms' ), __( 'Organisations', 'rooster-lms' ), self::ORGS_CAP, OrgsPage::class ),
			self::UNITS_SLUG           => array( __( 'Units', 'rooster-lms' ), __( 'Units', 'rooster-lms' ), self::ORGS_CAP, Structure\UnitsPage::class ),
			self::LEVELS_SLUG          => array( __( 'Levels and unit types', 'rooster-lms' ), __( 'Levels and unit types', 'rooster-lms' ), self::ORGS_CAP, Structure\LevelsPage::class ),
			self::UNIT_ROLES_SLUG      => array( __( 'Unit managers and roles', 'rooster-lms' ), __( 'Unit managers and roles', 'rooster-lms' ), self::ORGS_CAP, Structure\UnitRolesPage::class ),
			self::SEAT_POOLS_SLUG      => array( __( 'Seat pools', 'rooster-lms' ), __( 'Seat pools', 'rooster-lms' ), self::ORGS_CAP, Structure\SeatPoolsPage::class ),
			self::OFFERINGS_SLUG       => array( __( 'Offerings', 'rooster-lms' ), __( 'Offerings', 'rooster-lms' ), self::ORGS_CAP, Structure\OfferingsPage::class ),
			self::COHORTS_SLUG         => array( __( 'Cohorts and programme cohorts', 'rooster-lms' ), __( 'Cohorts and programme cohorts', 'rooster-lms' ), self::ORGS_CAP, Structure\CohortsPage::class ),
			self::JOB_ROLES_SLUG       => array( __( 'Job roles', 'rooster-lms' ), __( 'Job roles', 'rooster-lms' ), self::ORGS_CAP, JobRolesPage::class ),
			self::AUDIENCES_SLUG       => array( __( 'Audiences', 'rooster-lms' ), __( 'Audiences', 'rooster-lms' ), self::ORGS_CAP, AudiencesPage::class ),
			self::TEMPLATES_SLUG       => array( __( 'Access templates', 'rooster-lms' ), __( 'Access templates', 'rooster-lms' ), self::ORGS_CAP, TemplatesPage::class ),
			self::BULK_SLUG            => array( __( 'Bulk enrol', 'rooster-lms' ), __( 'Bulk enrol', 'rooster-lms' ), self::ORGS_CAP, BulkEnrolPage::class ),
			self::REPORT_SLUG          => array( __( 'Progress by organisation', 'rooster-lms' ), __( 'Progress by organisation', 'rooster-lms' ), self::REPORT_CAP, ReportPage::class ),
			self::FAVOURITES_SLUG      => array( __( 'Favourites and ratings', 'rooster-lms' ), __( 'Favourites and ratings', 'rooster-lms' ), self::REPORT_CAP, FavouritesRatingsPage::class ),
			self::CATEGORIES_SLUG      => array( __( 'Category tree', 'rooster-lms' ), __( 'Category tree', 'rooster-lms' ), self::CATEGORIES_CAP, CategoryTreePage::class ),
			self::NOTIFICATIONS_SLUG   => array( __( 'Notifications', 'rooster-lms' ), __( 'Notifications', 'rooster-lms' ), self::SETTINGS_CAP, NotificationsPage::class ),
			self::IMPORT_SLUG          => array( __( 'Import', 'rooster-lms' ), _x( 'Import', 'admin menu', 'rooster-lms' ), self::IMPORT_CAP, ImportPage::class ),
			self::ATTEMPTS_SLUG        => array( __( 'Quiz attempts', 'rooster-lms' ), __( 'Quiz attempts', 'rooster-lms' ), QuizScreens::CAP, AttemptsPage::class ),
			self::VERSIONS_SLUG        => array( __( 'Question versions', 'rooster-lms' ), __( 'Question versions', 'rooster-lms' ), QuizScreens::CAP, VersionsPage::class ),
			self::REGRADE_SLUG         => array( __( 'Regrade quizzes', 'rooster-lms' ), __( 'Regrade', 'rooster-lms' ), QuizScreens::CAP, RegradePage::class ),
			self::REEVALUATE_SLUG      => array( __( 'Re-evaluate quiz results', 'rooster-lms' ), __( 'Re-evaluate', 'rooster-lms' ), QuizScreens::CAP, ReevaluatePage::class ),
			self::GRADING_SLUG         => array( __( 'Grading', 'rooster-lms' ), __( 'Grading', 'rooster-lms' ), GradingPage::CAP, GradingPage::class ),
			self::RELEASE_SLUG         => array( __( 'Release results', 'rooster-lms' ), __( 'Release results', 'rooster-lms' ), ReleasePage::CAP, ReleasePage::class ),
			self::TIMING_SLUG          => array( __( 'Quiz timing', 'rooster-lms' ), __( 'Quiz timing', 'rooster-lms' ), TimingPage::CAP, TimingPage::class ),
			self::ANSWERS_SLUG         => array( __( 'Quiz answers', 'rooster-lms' ), __( 'Quiz answers', 'rooster-lms' ), AnswersPage::CAP, AnswersPage::class ),
			self::CERTIFICATES_SLUG    => array( __( 'Certificates', 'rooster-lms' ), __( 'Certificates', 'rooster-lms' ), self::ORGS_CAP, CertificatesPage::class ),
			self::CERT_TEMPLATES_SLUG  => array( __( 'Certificate templates', 'rooster-lms' ), __( 'Certificate templates', 'rooster-lms' ), CertificateTemplatesPage::CAP, CertificateTemplatesPage::class ),
			self::FEEDBACK_FORMS_SLUG  => array( __( 'Feedback forms', 'rooster-lms' ), __( 'Feedback forms', 'rooster-lms' ), FeedbackFormsPage::CAP, FeedbackFormsPage::class ),
			self::FEEDBACK_REPORT_SLUG => array( __( 'Feedback report', 'rooster-lms' ), __( 'Feedback report', 'rooster-lms' ), FeedbackReportPage::CAP, FeedbackReportPage::class ),
			self::PRIVACY_SLUG         => array( __( 'Privacy', 'rooster-lms' ), __( 'Privacy', 'rooster-lms' ), self::SETTINGS_CAP, PrivacyPage::class ),
			self::SETTINGS_SLUG        => array( __( 'Rooster LMS settings', 'rooster-lms' ), __( 'Settings', 'rooster-lms' ), self::SETTINGS_CAP, SettingsPage::class ),
			MA\FaqPage::SLUG           => array( __( 'FAQ library', 'rooster-lms' ), __( 'FAQ library', 'rooster-lms' ), MA\FaqPage::CAP, MA\FaqPage::class ),
			MA\LookupsPage::SLUG       => array( __( 'Levels and badges', 'rooster-lms' ), __( 'Levels and badges', 'rooster-lms' ), MA\LookupsPage::CAP, MA\LookupsPage::class ),
			MA\CommunityPage::SLUG     => array( __( 'Q&A, reviews and waitlists', 'rooster-lms' ), __( 'Q&A, reviews and waitlists', 'rooster-lms' ), MA\CommunityPage::CAP, MA\CommunityPage::class ),
			MA\PointsPage::SLUG        => array( _x( 'Points', 'gamification', 'rooster-lms' ), _x( 'Points', 'gamification', 'rooster-lms' ), MA\PointsPage::CAP, MA\PointsPage::class ),
			MA\GradeScalesPage::SLUG   => array( __( 'Grade scales', 'rooster-lms' ), __( 'Grade scales', 'rooster-lms' ), MA\GradeScalesPage::CAP, MA\GradeScalesPage::class ),
			MA\BanksPage::SLUG         => array( __( 'Question banks', 'rooster-lms' ), __( 'Question banks', 'rooster-lms' ), MA\BanksPage::CAP, MA\BanksPage::class ),
			MA\GradebookPage::SLUG     => array( __( 'Gradebook', 'rooster-lms' ), __( 'Gradebook', 'rooster-lms' ), MA\GradebookPage::CAP, MA\GradebookPage::class ),
			self::QUIZZES_SLUG         => array( __( 'Quizzes', 'rooster-lms' ), _x( 'Quizzes', 'admin menu', 'rooster-lms' ), Quizzes\QuizzesPage::CAP, Quizzes\QuizzesPage::class ),
			self::ASSIGNMENTS_SLUG     => array( _x( 'Assignments', 'homework', 'rooster-lms' ), _x( 'Assignments', 'homework', 'rooster-lms' ), Assignments\AssignmentsPage::CAP, Assignments\AssignmentsPage::class ),
			self::LESSONS_SLUG         => array( __( 'Lessons', 'rooster-lms' ), __( 'Lessons', 'rooster-lms' ), Lessons\LessonsPage::CAP, Lessons\LessonsPage::class ),
			self::H5P_SLUG             => array( __( 'Interactive content', 'rooster-lms' ), __( 'Interactive content', 'rooster-lms' ), \RoosterLMS\H5P\Admin\ContentsPage::CAP, \RoosterLMS\H5P\Admin\ContentsPage::class ),
			Reports\ReportsPage::SLUG  => array( __( 'Problem reports', 'rooster-lms' ), __( 'Problem reports', 'rooster-lms' ), Reports\ReportsPage::CAP, Reports\ReportsPage::class ),
			Skills\SkillsPage::SLUG    => array( __( 'Skills', 'rooster-lms' ), __( 'Skills', 'rooster-lms' ), Skills\SkillsPage::CAP, Skills\SkillsPage::class ),
		);
	}

	public function admin_menu(): void {
		foreach ( self::menu_pages() as $slug => $page ) {
			if ( self::GRADING_SLUG === $slug && ! GradingPage::visible() ) {
				continue;
			}
			if ( Reports\ReportsPage::SLUG === $slug && ! Reports\ReportsPage::visible() ) {
				continue;
			}
			add_submenu_page( self::PARENT, $page[0], $page[1], $page[2], $slug, \RoosterLMS\UI\Admin\Page::screen( array( new $page[3](), 'render' ) ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- one of the *_CAP constants above.
		}
	}

	public static function page_url( string $slug, array $args = array() ): string {
		return View::link( add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( self::PARENT ) ) );
	}

	public static function is_page( string $hook_suffix, string $slug ): bool {
		return str_ends_with( $hook_suffix, '_page_' . $slug );
	}

	public function enqueue( $hook_suffix ): void {
		$hook_suffix = is_string( $hook_suffix ) ? $hook_suffix : '';
		$ours        = false;
		foreach ( self::PAGES as $slug ) {
			$ours = $ours || self::is_page( $hook_suffix, $slug );
		}
		if ( ! $ours && in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			$screen = get_current_screen();
			$ours   = null !== $screen && in_array( $screen->post_type, array( PostTypes::COURSE, PostTypes::LESSON, PostTypes::QUIZ ), true );
		}
		if ( ! $ours ) {
			return;
		}
		\RoosterLMS\UI\Assets::enqueue_admin();
		wp_enqueue_style( \RoosterLMS\UI\Assets::ADMIN_STYLE );
		if ( self::is_page( $hook_suffix, self::TEMPLATES_SLUG ) && Request::int( 'template' ) > 0 ) {
			\RoosterLMS\UI\Assets::enqueue_matrix();
		}
		if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) && PostTypes::COURSE === get_current_screen()?->post_type ) {
			wp_enqueue_script( 'rooster-lms-instructors', plugins_url( 'assets/admin/instructors.js', ROOSTER_LMS_FILE ), array(), ROOSTER_LMS_VERSION, array( 'in_footer' => true ) );
		}
		if ( self::is_page( $hook_suffix, self::ORGS_SLUG ) && 'branding' === Request::key( 'tab' ) && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
	}
}
