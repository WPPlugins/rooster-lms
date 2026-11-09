<?php

namespace RoosterLMS\Domain;

use RoosterLMS\Categories\CategoryCounts;
use RoosterLMS\Categories\CategoryRepository;
use RoosterLMS\Categories\CategoryResolver;
use RoosterLMS\Categories\CategoryService;
use RoosterLMS\Content\CatalogueVisibility;
use RoosterLMS\Content\CourseCatalogue;
use RoosterLMS\Content\CourseRepository;
use RoosterLMS\Content\CourseService;
use RoosterLMS\Content\CurriculumRepository;
use RoosterLMS\Content\CurriculumService;
use RoosterLMS\Content\PostResolver;
use RoosterLMS\Content\UnitRepository;
use RoosterLMS\Enrolment\AccessGate;
use RoosterLMS\Enrolment\EnrolmentRepository;
use RoosterLMS\Enrolment\GrantRepository;
use RoosterLMS\Enrolment\GrantService;
use RoosterLMS\Orgs\CatalogueRepository;
use RoosterLMS\Orgs\CatalogueService;
use RoosterLMS\Orgs\MemberRepository;
use RoosterLMS\Orgs\MemberService;
use RoosterLMS\Orgs\OrgRepository;
use RoosterLMS\Orgs\OrgService;
use RoosterLMS\Orgs\People;
use RoosterLMS\Orgs\ProtectedAccounts;
use RoosterLMS\Progress\ProgressRepository;
use RoosterLMS\Progress\ProgressService;
use RoosterLMS\Reports\MyCourses;
use RoosterLMS\Reports\OrgProgressReport;

defined( 'ABSPATH' ) || exit;

final class Services {

	private static array $instances = array();

	private static function get( string $class_name ): object {
		if ( ! isset( self::$instances[ $class_name ] ) ) {
			self::$instances[ $class_name ] = new $class_name();
		}
		return self::$instances[ $class_name ];
	}

	public static function orgs(): OrgService {
		return self::get( OrgService::class );
	}

	public static function org_repo(): OrgRepository {
		return self::get( OrgRepository::class );
	}

	public static function members(): MemberService {
		return self::get( MemberService::class );
	}

	public static function member_repo(): MemberRepository {
		return self::get( MemberRepository::class );
	}

	public static function catalogue(): CatalogueService {
		return self::get( CatalogueService::class );
	}

	public static function catalogue_repo(): CatalogueRepository {
		return self::get( CatalogueRepository::class );
	}

	public static function people(): People {
		return self::get( People::class );
	}

	public static function courses(): CourseService {
		return self::get( CourseService::class );
	}

	public static function course_repo(): CourseRepository {
		return self::get( CourseRepository::class );
	}

	public static function unit_repo(): UnitRepository {
		return self::get( UnitRepository::class );
	}

	public static function posts(): PostResolver {
		return self::get( PostResolver::class );
	}

	public static function curriculum(): CurriculumService {
		return self::get( CurriculumService::class );
	}

	public static function curriculum_repo(): CurriculumRepository {
		return self::get( CurriculumRepository::class );
	}

	public static function course_catalogue(): CourseCatalogue {
		return self::get( CourseCatalogue::class );
	}

	public static function grants(): GrantService {
		return self::get( GrantService::class );
	}

	public static function grant_repo(): GrantRepository {
		return self::get( GrantRepository::class );
	}

	public static function enrolment_repo(): EnrolmentRepository {
		return self::get( EnrolmentRepository::class );
	}

	public static function gate(): AccessGate {
		return self::get( AccessGate::class );
	}

	public static function progress(): ProgressService {
		return self::get( ProgressService::class );
	}

	public static function progress_repo(): ProgressRepository {
		return self::get( ProgressRepository::class );
	}

	public static function org_report(): OrgProgressReport {
		return self::get( OrgProgressReport::class );
	}

	public static function my_courses(): MyCourses {
		return self::get( MyCourses::class );
	}

	public static function categories(): CategoryService {
		return self::get( CategoryService::class );
	}

	public static function category_repo(): CategoryRepository {
		return self::get( CategoryRepository::class );
	}

	public static function category_resolver(): CategoryResolver {
		return self::get( CategoryResolver::class );
	}

	public static function category_counts(): CategoryCounts {
		return self::get( CategoryCounts::class );
	}

	public static function visibility(): CatalogueVisibility {
		return self::get( CatalogueVisibility::class );
	}

	public static function job_roles(): \RoosterLMS\Orgs\JobRoleService {
		return self::get( \RoosterLMS\Orgs\JobRoleService::class );
	}

	public static function job_role_repo(): \RoosterLMS\Orgs\JobRoleRepository {
		return self::get( \RoosterLMS\Orgs\JobRoleRepository::class );
	}

	public static function locations(): \RoosterLMS\Orgs\LocationService {
		return self::get( \RoosterLMS\Orgs\LocationService::class );
	}

	public static function location_repo(): \RoosterLMS\Orgs\LocationRepository {
		return self::get( \RoosterLMS\Orgs\LocationRepository::class );
	}

	public static function audiences(): \RoosterLMS\Orgs\AudienceService {
		return self::get( \RoosterLMS\Orgs\AudienceService::class );
	}

	public static function audience_repo(): \RoosterLMS\Orgs\AudienceRepository {
		return self::get( \RoosterLMS\Orgs\AudienceRepository::class );
	}

	public static function access_templates(): \RoosterLMS\Orgs\AccessTemplateService {
		return self::get( \RoosterLMS\Orgs\AccessTemplateService::class );
	}

	public static function access_rule_repo(): \RoosterLMS\Orgs\AccessRuleRepository {
		return self::get( \RoosterLMS\Orgs\AccessRuleRepository::class );
	}

	public static function programme_gate(): \RoosterLMS\Orgs\ProgrammeGate {
		return self::get( \RoosterLMS\Orgs\ProgrammeGate::class );
	}

	public static function programme(): \RoosterLMS\Enrolment\Programme {
		return self::get( \RoosterLMS\Enrolment\Programme::class );
	}

	public static function bulk_enroller(): \RoosterLMS\Enrolment\BulkEnroller {
		return self::get( \RoosterLMS\Enrolment\BulkEnroller::class );
	}

	public static function registration(): \RoosterLMS\Orgs\Registration {
		return self::get( \RoosterLMS\Orgs\Registration::class );
	}

	public static function staff_import(): \RoosterLMS\Orgs\StaffImport {
		return self::get( \RoosterLMS\Orgs\StaffImport::class );
	}

	public static function strings(): \RoosterLMS\I18n\Strings {
		return self::get( \RoosterLMS\I18n\Strings::class );
	}

	public static function notifier(): \RoosterLMS\Notify\Notifier {
		return self::get( \RoosterLMS\Notify\Notifier::class );
	}

	public static function syllabus(): \RoosterLMS\Notify\Syllabus {
		return self::get( \RoosterLMS\Notify\Syllabus::class );
	}

	public static function branded_renderer(): \RoosterLMS\Notify\BrandedRenderer {
		return self::get( \RoosterLMS\Notify\BrandedRenderer::class );
	}

	public static function runs(): \RoosterLMS\Jobs\Runs {
		return self::get( \RoosterLMS\Jobs\Runs::class );
	}

	public static function report_export(): \RoosterLMS\Reports\Export\ReportExport {
		return self::get( \RoosterLMS\Reports\Export\ReportExport::class );
	}

	public static function imports(): \RoosterLMS\Import\ImportService {
		return self::get( \RoosterLMS\Import\ImportService::class );
	}

	public static function archive(): \RoosterLMS\Import\ArchiveRepository {
		return self::get( \RoosterLMS\Import\ArchiveRepository::class );
	}

	public static function question_parser(): \RoosterLMS\Assessment\QuestionParser {
		return self::get( \RoosterLMS\Assessment\QuestionParser::class );
	}

	public static function quiz_sync(): \RoosterLMS\Assessment\QuizSync {
		return self::get( \RoosterLMS\Assessment\QuizSync::class );
	}

	public static function quizzes(): \RoosterLMS\Assessment\QuizService {
		return self::get( \RoosterLMS\Assessment\QuizService::class );
	}

	public static function quiz_repo(): \RoosterLMS\Assessment\QuizRepository {
		return self::get( \RoosterLMS\Assessment\QuizRepository::class );
	}

	public static function grader(): \RoosterLMS\Assessment\Grader {
		return self::get( \RoosterLMS\Assessment\Grader::class );
	}

	public static function attempts(): \RoosterLMS\Assessment\AttemptService {
		return self::get( \RoosterLMS\Assessment\AttemptService::class );
	}

	public static function attempt_repo(): \RoosterLMS\Assessment\AttemptRepository {
		return self::get( \RoosterLMS\Assessment\AttemptRepository::class );
	}

	public static function review(): \RoosterLMS\Assessment\ReviewRenderer {
		return self::get( \RoosterLMS\Assessment\ReviewRenderer::class );
	}

	public static function quiz_reports(): \RoosterLMS\Assessment\Reports\QuizReports {
		return self::get( \RoosterLMS\Assessment\Reports\QuizReports::class );
	}

	public static function attempt_allowances(): \RoosterLMS\Assessment\Reports\AttemptAllowances {
		return self::get( \RoosterLMS\Assessment\Reports\AttemptAllowances::class );
	}

	public static function answer_corrections(): \RoosterLMS\Assessment\Reports\AnswerCorrections {
		return self::get( \RoosterLMS\Assessment\Reports\AnswerCorrections::class );
	}

	public static function grade_access(): \RoosterLMS\Assessment\GradeAccess {
		return self::get( \RoosterLMS\Assessment\GradeAccess::class );
	}

	public static function grading_queue(): \RoosterLMS\Assessment\GradingQueue {
		return self::get( \RoosterLMS\Assessment\GradingQueue::class );
	}

	public static function regrades(): \RoosterLMS\Assessment\RegradeService {
		return self::get( \RoosterLMS\Assessment\RegradeService::class );
	}

	public static function snapshots(): \RoosterLMS\Assessment\SnapshotRepository {
		return self::get( \RoosterLMS\Assessment\SnapshotRepository::class );
	}

	public static function quiz_impact(): \RoosterLMS\Assessment\QuizImpact {
		return self::get( \RoosterLMS\Assessment\QuizImpact::class );
	}

	public static function quiz_versions(): \RoosterLMS\Assessment\QuizVersions {
		return self::get( \RoosterLMS\Assessment\QuizVersions::class );
	}

	public static function reevaluations(): \RoosterLMS\Assessment\ReevaluateService {
		return self::get( \RoosterLMS\Assessment\ReevaluateService::class );
	}

	public static function certificates(): \RoosterLMS\Certificates\CertificateService {
		return self::get( \RoosterLMS\Certificates\CertificateService::class );
	}

	public static function certificate_repo(): \RoosterLMS\Certificates\CertificateRepository {
		return self::get( \RoosterLMS\Certificates\CertificateRepository::class );
	}

	public static function certificate_renderer(): \RoosterLMS\Certificates\CertificateRenderer {
		return self::get( \RoosterLMS\Certificates\CertificateRenderer::class );
	}

	public static function cert_templates(): \RoosterLMS\Certificates\TemplateMap {
		return self::get( \RoosterLMS\Certificates\TemplateMap::class );
	}

	public static function prerequisites(): \RoosterLMS\Content\PrerequisiteService {
		return self::get( \RoosterLMS\Content\PrerequisiteService::class );
	}

	public static function prerequisite_repo(): \RoosterLMS\Content\PrerequisiteRepository {
		return self::get( \RoosterLMS\Content\PrerequisiteRepository::class );
	}

	public static function prerequisite_paths(): \RoosterLMS\Content\PrerequisitePaths {
		return self::get( \RoosterLMS\Content\PrerequisitePaths::class );
	}

	public static function course_staff(): \RoosterLMS\Content\CourseStaffService {
		return self::get( \RoosterLMS\Content\CourseStaffService::class );
	}

	public static function user_data(): \RoosterLMS\Privacy\UserDataRegistry {
		return self::get( \RoosterLMS\Privacy\UserDataRegistry::class );
	}

	public static function user_cleanup(): \RoosterLMS\Privacy\UserCleanup {
		return self::get( \RoosterLMS\Privacy\UserCleanup::class );
	}

	public static function policy_repo(): \RoosterLMS\Assessment\PolicyRepository {
		return self::get( \RoosterLMS\Assessment\PolicyRepository::class );
	}

	public static function policy_resolver(): \RoosterLMS\Assessment\PolicyResolver {
		return self::get( \RoosterLMS\Assessment\PolicyResolver::class );
	}

	public static function policies(): \RoosterLMS\Assessment\PolicyService {
		return self::get( \RoosterLMS\Assessment\PolicyService::class );
	}

	public static function sequential(): \RoosterLMS\Assessment\SequentialAttempts {
		return self::get( \RoosterLMS\Assessment\SequentialAttempts::class );
	}

	public static function releases(): \RoosterLMS\Assessment\ReleaseService {
		return self::get( \RoosterLMS\Assessment\ReleaseService::class );
	}

	public static function learner_view(): \RoosterLMS\Assessment\LearnerView {
		return self::get( \RoosterLMS\Assessment\LearnerView::class );
	}

	public static function response_validator(): \RoosterLMS\Assessment\ResponseValidator {
		return self::get( \RoosterLMS\Assessment\ResponseValidator::class );
	}

	public static function timing_report(): \RoosterLMS\Assessment\TimingReport {
		return self::get( \RoosterLMS\Assessment\TimingReport::class );
	}

	public static function answers_report(): \RoosterLMS\Assessment\Reports\AnswersReport {
		return self::get( \RoosterLMS\Assessment\Reports\AnswersReport::class );
	}

	public static function cohort_repo(): \RoosterLMS\Orgs\CohortRepository {
		return self::get( \RoosterLMS\Orgs\CohortRepository::class );
	}

	public static function cohorts(): \RoosterLMS\Orgs\CohortService {
		return self::get( \RoosterLMS\Orgs\CohortService::class );
	}

	public static function accommodations(): \RoosterLMS\Orgs\AccommodationService {
		return self::get( \RoosterLMS\Orgs\AccommodationService::class );
	}

	public static function feedback_repo(): \RoosterLMS\Feedback\FeedbackRepository {
		return self::get( \RoosterLMS\Feedback\FeedbackRepository::class );
	}

	public static function feedback(): \RoosterLMS\Feedback\FeedbackService {
		return self::get( \RoosterLMS\Feedback\FeedbackService::class );
	}

	public static function feedback_report(): \RoosterLMS\Feedback\FeedbackReport {
		return self::get( \RoosterLMS\Feedback\FeedbackReport::class );
	}

	public static function live_sessions(): \RoosterLMS\Live\SessionService {
		return self::get( \RoosterLMS\Live\SessionService::class );
	}

	public static function live_session_repo(): \RoosterLMS\Live\SessionRepository {
		return self::get( \RoosterLMS\Live\SessionRepository::class );
	}

	public static function live_visibility(): \RoosterLMS\Live\Visibility {
		return self::get( \RoosterLMS\Live\Visibility::class );
	}

	public static function live_providers(): \RoosterLMS\Live\Providers\Registry {
		return self::get( \RoosterLMS\Live\Providers\Registry::class );
	}

	public static function grant_scope(): \RoosterLMS\Enrolment\GrantScope {
		return self::get( \RoosterLMS\Enrolment\GrantScope::class );
	}

	public static function capacity(): \RoosterLMS\Enrolment\Capacity {
		return self::get( \RoosterLMS\Enrolment\Capacity::class );
	}

	public static function delivery(): \RoosterLMS\Content\DeliveryService {
		return self::get( \RoosterLMS\Content\DeliveryService::class );
	}

	public static function course_links(): \RoosterLMS\Content\CourseLinks {
		return self::get( \RoosterLMS\Content\CourseLinks::class );
	}

	public static function plan_repo(): \RoosterLMS\Plans\PlanRepository {
		return self::get( \RoosterLMS\Plans\PlanRepository::class );
	}

	public static function plans(): \RoosterLMS\Plans\PlanService {
		return self::get( \RoosterLMS\Plans\PlanService::class );
	}

	public static function plan_assignments(): \RoosterLMS\Plans\PlanAssignments {
		return self::get( \RoosterLMS\Plans\PlanAssignments::class );
	}

	public static function plan_lifecycle(): \RoosterLMS\Plans\PlanLifecycle {
		return self::get( \RoosterLMS\Plans\PlanLifecycle::class );
	}

	public static function venue_repo(): \RoosterLMS\Venues\VenueRepository {
		return self::get( \RoosterLMS\Venues\VenueRepository::class );
	}

	public static function venues(): \RoosterLMS\Venues\VenueService {
		return self::get( \RoosterLMS\Venues\VenueService::class );
	}

	public static function materials(): \RoosterLMS\Materials\MaterialService {
		return self::get( \RoosterLMS\Materials\MaterialService::class );
	}

	public static function live_phases(): \RoosterLMS\Live\PhaseService {
		return self::get( \RoosterLMS\Live\PhaseService::class );
	}

	public static function attendance(): \RoosterLMS\Attendance\AttendanceService {
		return self::get( \RoosterLMS\Attendance\AttendanceService::class );
	}

	public static function consent(): \RoosterLMS\Consent\ConsentService {
		return self::get( \RoosterLMS\Consent\ConsentService::class );
	}

	public static function offers(): \RoosterLMS\Commerce\OfferService {
		return self::get( \RoosterLMS\Commerce\OfferService::class );
	}

	public static function sales(): \RoosterLMS\Commerce\SaleService {
		return self::get( \RoosterLMS\Commerce\SaleService::class );
	}

	public static function registration_forms(): \RoosterLMS\Registration\FormService {
		return self::get( \RoosterLMS\Registration\FormService::class );
	}

	public static function registration_pending(): \RoosterLMS\Registration\PendingService {
		return self::get( \RoosterLMS\Registration\PendingService::class );
	}

	public static function org_unit_repo(): \RoosterLMS\Orgs\OrgUnitRepository {
		return self::get( \RoosterLMS\Orgs\OrgUnitRepository::class );
	}

	public static function org_units(): \RoosterLMS\Orgs\OrgUnitService {
		return self::get( \RoosterLMS\Orgs\OrgUnitService::class );
	}

	public static function role_assignment_repo(): \RoosterLMS\Orgs\RoleAssignmentRepository {
		return self::get( \RoosterLMS\Orgs\RoleAssignmentRepository::class );
	}

	public static function role_assignments(): \RoosterLMS\Orgs\RoleAssignmentService {
		return self::get( \RoosterLMS\Orgs\RoleAssignmentService::class );
	}

	public static function offering_repo(): \RoosterLMS\Orgs\OfferingRepository {
		return self::get( \RoosterLMS\Orgs\OfferingRepository::class );
	}

	public static function offerings(): \RoosterLMS\Orgs\OfferingService {
		return self::get( \RoosterLMS\Orgs\OfferingService::class );
	}

	public static function placement_repo(): \RoosterLMS\Orgs\PlacementRepository {
		return self::get( \RoosterLMS\Orgs\PlacementRepository::class );
	}

	public static function placements(): \RoosterLMS\Orgs\PlacementService {
		return self::get( \RoosterLMS\Orgs\PlacementService::class );
	}

	public static function steering(): \RoosterLMS\Orgs\SteeringResolver {
		return self::get( \RoosterLMS\Orgs\SteeringResolver::class );
	}

	public static function unit_settings(): \RoosterLMS\Orgs\UnitSettings {
		return self::get( \RoosterLMS\Orgs\UnitSettings::class );
	}

	public static function person_repo(): \RoosterLMS\Persons\PersonRepository {
		return self::get( \RoosterLMS\Persons\PersonRepository::class );
	}

	public static function persons(): \RoosterLMS\Persons\PersonService {
		return self::get( \RoosterLMS\Persons\PersonService::class );
	}

	public static function person_groups(): \RoosterLMS\Persons\GroupService {
		return self::get( \RoosterLMS\Persons\GroupService::class );
	}

	public static function person_links(): \RoosterLMS\Persons\LinkService {
		return self::get( \RoosterLMS\Persons\LinkService::class );
	}

	public static function person_vocabularies(): \RoosterLMS\Persons\Vocabularies {
		return self::get( \RoosterLMS\Persons\Vocabularies::class );
	}

	public static function person_texts(): \RoosterLMS\Persons\TextPosts {
		return self::get( \RoosterLMS\Persons\TextPosts::class );
	}

	public static function staff_profiles(): \RoosterLMS\Persons\StaffProfiles {
		return self::get( \RoosterLMS\Persons\StaffProfiles::class );
	}

	public static function course_levels(): \RoosterLMS\CourseInfo\Levels {
		return self::get( \RoosterLMS\CourseInfo\Levels::class );
	}

	public static function course_badges(): \RoosterLMS\CourseInfo\Badges {
		return self::get( \RoosterLMS\CourseInfo\Badges::class );
	}

	public static function course_details(): \RoosterLMS\CourseInfo\CourseDetails {
		return self::get( \RoosterLMS\CourseInfo\CourseDetails::class );
	}

	public static function course_files(): \RoosterLMS\CourseInfo\CourseFiles {
		return self::get( \RoosterLMS\CourseInfo\CourseFiles::class );
	}

	public static function faqs(): \RoosterLMS\Faq\FaqService {
		return self::get( \RoosterLMS\Faq\FaqService::class );
	}

	public static function faq_links(): \RoosterLMS\Faq\FaqLinks {
		return self::get( \RoosterLMS\Faq\FaqLinks::class );
	}

	public static function media(): \RoosterLMS\Media\MediaService {
		return self::get( \RoosterLMS\Media\MediaService::class );
	}

	public static function media_repo(): \RoosterLMS\Media\MediaRepository {
		return self::get( \RoosterLMS\Media\MediaRepository::class );
	}

	public static function media_progress(): \RoosterLMS\Media\MediaProgressService {
		return self::get( \RoosterLMS\Media\MediaProgressService::class );
	}

	public static function discussions(): \RoosterLMS\Community\Discussions {
		return self::get( \RoosterLMS\Community\Discussions::class );
	}

	public static function reviews(): \RoosterLMS\Community\Reviews {
		return self::get( \RoosterLMS\Community\Reviews::class );
	}

	public static function waitlist(): \RoosterLMS\Community\Waitlist {
		return self::get( \RoosterLMS\Community\Waitlist::class );
	}

	public static function wishlist(): \RoosterLMS\Community\Wishlist {
		return self::get( \RoosterLMS\Community\Wishlist::class );
	}

	public static function banks(): \RoosterLMS\Assessment\Banks {
		return self::get( \RoosterLMS\Assessment\Banks::class );
	}

	public static function question_categories(): \RoosterLMS\Assessment\QuestionCategories {
		return self::get( \RoosterLMS\Assessment\QuestionCategories::class );
	}

	public static function grade_scales(): \RoosterLMS\Grades\GradeScales {
		return self::get( \RoosterLMS\Grades\GradeScales::class );
	}

	public static function assignments(): \RoosterLMS\Assessment\AssignmentService {
		return self::get( \RoosterLMS\Assessment\AssignmentService::class );
	}

	public static function points_repo(): \RoosterLMS\Points\PointsRepository {
		return self::get( \RoosterLMS\Points\PointsRepository::class );
	}

	public static function points(): \RoosterLMS\Points\PointsService {
		return self::get( \RoosterLMS\Points\PointsService::class );
	}

	public static function online_tests(): \RoosterLMS\OnlineTests\OnlineTests {
		return self::get( \RoosterLMS\OnlineTests\OnlineTests::class );
	}

	public static function external_courses(): \RoosterLMS\External\ExternalCourses {
		return self::get( \RoosterLMS\External\ExternalCourses::class );
	}

	public static function skill_repo(): \RoosterLMS\Skills\SkillRepository {
		return self::get( \RoosterLMS\Skills\SkillRepository::class );
	}

	public static function skills(): \RoosterLMS\Skills\SkillService {
		return self::get( \RoosterLMS\Skills\SkillService::class );
	}

	public static function reset(): void {
		self::$instances = array();
		\RoosterLMS\Persons\PersonCaps::forget();
		\RoosterLMS\Persons\ApparentRoot::forget();
		\RoosterLMS\Orgs\Levels::forget();
		\RoosterLMS\Orgs\OrgSignatures::forget();
		ProtectedAccounts::forget();
		\RoosterLMS\Account\AccountViewer::reset();
		\RoosterLMS\Account\Render\Announcements::reset();
		\RoosterLMS\Core\InstructorCaps::forget();
		\RoosterLMS\Messages\MessagesModule::reset();
		\RoosterLMS\Admin\Structure\Pickers::forget();
		\RoosterLMS\Assessment\PolicyValues::forget_fields();
		\RoosterLMS\Admin\Questions\QuestionMetadata::forget();
		\RoosterLMS\Orgs\ApparentRoot::forget();
		\RoosterLMS\CourseInfo\PageTemplates::forget();

		\RoosterLMS\Media\MediaSettings::forget();

		\RoosterLMS\Community\CourseFacts::forget();

		\RoosterLMS\Learn\QaView::forget();
		\RoosterLMS\Learn\LessonExtras::reset();
		\RoosterLMS\Display\CoursePage::forget();
		\RoosterLMS\Display\FaqQuery::forget();
		\RoosterLMS\Attendance\DoorAccess::forget();
		\RoosterLMS\Invitations\InvitationRepository::forget();
	}
}
