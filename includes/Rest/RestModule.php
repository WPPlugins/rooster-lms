<?php

namespace RoosterLMS\Rest;

use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class RestModule {

	public const CONTROLLERS = array(
		EnrolmentsController::class,
		ItemsController::class,
		MeController::class,
		OrgsController::class,
		OrgMembersController::class,
		OrgCatalogueController::class,
		OrgGrantsController::class,
		OrgReportsController::class,
		CategoriesController::class,
		CoursesController::class,
		JobRolesController::class,
		LocationsController::class,
		AudiencesController::class,
		AccessTemplatesController::class,
		OrgSettingsController::class,
		OrgRegistrationValuesController::class,
		StaffController::class,
		BulkController::class,
		RunsController::class,
		ExportsController::class,
		DashboardController::class,
		NotificationsController::class,
		ImportsController::class,
		AttemptsController::class,
		GradingController::class,
		RegradesController::class,
		CertificatesController::class,
		CertificatePreviewController::class,
		CyclesController::class,
		QuizEditController::class,
		ReevaluationsController::class,
		TablesController::class,
		CurriculumController::class,
		ListOrderController::class,
		UiPrefsController::class,
		RoosterSignupController::class,
		PolicyController::class,
		ReleasesController::class,
		CohortsController::class,
		AccommodationController::class,
		FeedbackController::class,
		TimingController::class,
		ReportExportsController::class,
		FrontController::class,
		AccountController::class,
		AnnouncementsController::class,
		AnalyticsController::class,
		InstructorsController::class,
		LiveController::class,
		CalendarController::class,
		BuilderController::class,
		\RoosterLMS\CourseInfo\Rest\LookupsController::class,
		\RoosterLMS\CourseInfo\Rest\CourseDetailsController::class,
		\RoosterLMS\CourseInfo\Rest\CourseFilesController::class,
		\RoosterLMS\Faq\Rest\FaqController::class,

		\RoosterLMS\Media\MediaController::class,

		\RoosterLMS\Community\Rest\DiscussionsController::class,
		\RoosterLMS\Community\Rest\ReviewsController::class,
		\RoosterLMS\Community\Rest\WaitlistController::class,
		\RoosterLMS\Community\Rest\WishlistController::class,

		\RoosterLMS\Rest\QuestionBanksController::class,
		\RoosterLMS\Rest\GradeScalesController::class,
		\RoosterLMS\Rest\AssignmentsController::class,

		\RoosterLMS\Points\PointsController::class,

		\RoosterLMS\OnlineTests\OnlineTestsController::class,
		\RoosterLMS\Learn\QaController::class,
		\RoosterLMS\External\Rest\ExternalCoursesController::class,
		\RoosterLMS\CourseBuilder\Rest\CourseBuilderController::class,
		\RoosterLMS\CourseBuilder\Rest\ContentController::class,
		\RoosterLMS\Admin\Quizzes\QuizListController::class,
		\RoosterLMS\Admin\Questions\QuestionsController::class,
		\RoosterLMS\Admin\Lessons\LessonsController::class,
		\RoosterLMS\Rest\CourseListController::class,
		\RoosterLMS\CourseBuilder\Rest\LessonBuilderController::class,
		\RoosterLMS\CourseBuilder\Rest\SettingsController::class,
		OrgRegistrationController::class,
		QuizReportsController::class,
		H5PController::class,
		SkillsController::class,
		ItemFactsController::class,

	);

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'translate_error' ), 10, 3 );
		( new DownloadRoute() )->register();
	}

	public static function translate_error( $response, $handler, $request ) {
		unset( $handler );
		if ( ! $response instanceof \WP_Error || ! $request instanceof \WP_REST_Request || ! str_starts_with( (string) $request->get_route(), '/' . Controller::NAMESPACE . '/' ) ) {
			return $response;
		}
		$lang = $request->get_param( 'lang' );
		$lang = is_string( $lang ) ? Language::normalize( $lang ) : '';
		if ( '' === $lang || ! in_array( $lang, Args::languages(), true ) ) {
			return $response;
		}
		$code    = (string) $response->get_error_code();
		$message = Switcher::with(
			$lang,
			static function () use ( $code ): ?string {
				return Errors::message_for( $code );
			}
		);
		if ( ! is_string( $message ) ) {
			return $response;
		}
		$translated = new \WP_Error( $code, $message, $response->get_error_data( $code ) );
		foreach ( $response->get_error_codes() as $other ) {
			if ( $other !== $code ) {
				foreach ( $response->get_error_messages( $other ) as $text ) {
					$translated->add( $other, $text, $response->get_error_data( $other ) );
				}
			}
		}
		return $translated;
	}

	public static function register_routes(): void {
		foreach ( self::CONTROLLERS as $class ) {
			( new $class() )->register_routes();
		}
	}
}
