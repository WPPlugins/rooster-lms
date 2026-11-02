<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\Feedback\FeedbackPrompt;
use RoosterLMS\Feedback\FeedbackQuery;
use RoosterLMS\Feedback\FeedbackReport;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class FeedbackController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/courses/(?P<id>\d+)/feedback',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'      => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'section' => Args::schema(
							array(
								'description' => __( 'The chapter (curriculum section ID) whose forms to return; 0 = the course end.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'category' => Args::schema(
							array(
								'description' => __( 'A category point: the course category (a module or programme) whose forms to return, with section 0; 0 = a course point.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'lang'    => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'      => Args::id( __( 'Canonical course ID.', 'rooster-lms' ) ),
						'form_id' => Args::schema(
							array(
								'description' => __( 'Feedback form ID.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 1,
								'required'    => true,
							)
						),
						'section' => Args::schema(
							array(
								'description' => __( 'The chapter (curriculum section ID) answered; 0 = the course end.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'required'    => true,
							)
						),
						'category' => Args::schema(
							array(
								'description' => __( 'A category point answered: the course category (a module or programme) completed, with section 0; 0 = a course point.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'answers' => Args::answers(),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/reports/feedback',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'report' ),
					'permission_callback' => array( $this, 'can_report' ),
					'args'                => array(
						'org'       => Args::schema(
							array(
								'description' => __( 'Organisation ID; 0 = every organisation (site-wide reports).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'course_id' => Args::schema(
							array(
								'description' => __( 'Only this course (0 = every course).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'section'   => Args::schema(
							array(
								'description' => __( 'Only this chapter (section ID); 0 = the course end; -1 = every point.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => -1,
								'default'     => -1,
							)
						),
						'category_id' => Args::schema(
							array(
								'description' => __( 'Only the responses at this category point (a module or programme completed; 0 = every point).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'form_id'   => Args::schema(
							array(
								'description' => __( 'Only this feedback form (0 = every form).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'cohort_id' => Args::schema(
							array(
								'description' => __( 'Only this cohort (0 = every cohort).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'from'      => self::date_arg( __( 'Responses submitted from this UTC date or time (Y-m-d or Y-m-d H:i:s).', 'rooster-lms' ) ),
						'to'        => self::date_arg( __( 'Responses submitted up to this UTC date (the whole day) or time.', 'rooster-lms' ) ),
						'after'     => Args::schema(
							array(
								'description' => __( 'Comments cursor (the `next` of the previous page; 0 = the first page).', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 0,
								'default'     => 0,
							)
						),
						'limit'     => Args::schema(
							array(
								'description' => __( 'Comments per page.', 'rooster-lms' ),
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => 200,
								'default'     => 50,
							)
						),
						'lang'      => Args::lang(),
					),
				),
			)
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user      = self::user();
				$course_id = self::int( $request, 'id' );
				$section   = self::int( $request, 'section' );
				self::require_enrolment( $user, $course_id );
				$prompts = Services::feedback()->prompts( $user, $course_id );
				$forms   = array();
				$category = self::int( $request, 'category' );
				foreach ( $prompts as $prompt ) {
					if ( $prompt->section_id !== $section || $prompt->category_id !== $category ) {
						continue;
					}
					$response = null === $prompt->response_id ? null : Services::feedback()->response_of( $user, $course_id, $prompt->form->id, $section, $category );
					$forms[]  = array(
						'form_id'  => $prompt->form->id,
						'privacy'  => $prompt->form->privacy->slug(),
						'editable' => $prompt->form->editable,
						'view'     => Services::feedback()->view( $prompt->form->id, $lang )->to_array(),
						'response' => null === $response ? null : array(
							'response_id'  => $response['id'],
							'submitted_at' => $response['submitted_at'],
							'updated_at'   => $response['updated_at'],
							'values'       => (object) $response['values'],
						),
					);
				}
				return self::no_store(
					array(
						'prompts' => array_map( static fn( FeedbackPrompt $p ): array => $p->to_array(), $prompts ),
						'forms'   => $forms,
					)
				);
			}
		);
	}

	public function submit( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$user      = self::user();
				$course_id = self::int( $request, 'id' );
				$section   = self::int( $request, 'section' );
				$form_id   = self::int( $request, 'form_id' );
				$answers   = $request->get_param( 'answers' );
				$id        = Services::feedback()->submit( $user, $course_id, $section, $form_id, is_array( $answers ) ? $answers : array(), $lang, Actor::learner( $user ), self::int( $request, 'category' ) );
				return self::no_store( array( 'response_id' => $id ) );
			}
		);
	}

	public function can_report( \WP_REST_Request $request ) {
		$org = self::int( $request, 'org' );
		return $org > 0 ? $this->can( 'rooster_lms_view_org_reports', $org ) : $this->can( 'rooster_lms_view_all_reports' );
	}

	public function report( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$from        = self::str( $request, 'from' );
				$to          = self::str( $request, 'to' );
				$query       = new FeedbackQuery(
					self::int( $request, 'org' ),
					self::int( $request, 'course_id' ),
					self::int( $request, 'section' ),
					self::int( $request, 'form_id' ),
					self::int( $request, 'cohort_id' ),
					'' === $from ? null : $from,
					'' === $to ? null : $to,
					self::int( $request, 'category_id' )
				);
				$scope       = OrgScope::for_user( self::user() );
				$report      = Services::feedback_report();
				$aggregates  = $report->aggregates( $query, $scope );
				$comments    = $report->comments( $query, $scope, self::int( $request, 'after' ), self::int( $request, 'limit' ) );
				$calibration = $report->calibration( $query, $scope );
				$suppressed  = count( array_filter( $aggregates, static fn( array $c ): bool => $c['suppressed'] ) )
					+ count( array_filter( $calibration, static fn( array $c ): bool => $c['suppressed'] ) );
				foreach ( $aggregates as $i => $cell ) {
					$aggregates[ $i ]['labels'] = (object) $cell['labels'];
				}
				return self::no_store(
					array(
						'aggregates'    => $aggregates,
						'comments_page' => $comments,
						'calibration'   => $calibration,
						'suppressed'    => $suppressed,
						'min_group'     => FeedbackReport::min_group(),
					)
				);
			}
		);
	}

	private static function require_enrolment( int $user_id, int $course_id ): void {
		$enrolment = Services::enrolment_repo()->for_user( $user_id, array( $course_id ) )[ $course_id ] ?? null;
		if ( null !== $enrolment && EnrolmentStatus::ACTIVE === $enrolment->status ) {
			return;
		}
		if ( null === $enrolment && null === Services::course_repo()->get( $course_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		DomainError::raise( ErrorCode::NOT_ENROLLED, array( 'reason' => 'not_enrolled' ) );
	}

	private static function date_arg( string $description ): array {
		return Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'pattern'     => '^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$',
			)
		);
	}
}
