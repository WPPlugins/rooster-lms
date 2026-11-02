<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Assessment\AssignmentService;
use RoosterLMS\Assessment\SubmissionFiles;
use RoosterLMS\Core\Settings;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\RangeStreamer;

defined( 'ABSPATH' ) || exit;

final class AssignmentsController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$files = array(
			'description' => __( 'Attachments: {id, kind (1 file, 2 audio, 3 video)} or bare IDs.', 'rooster-lms' ),
			'type'        => 'array',
			'maxItems'    => 50,
			'default'     => array(),
		);
		$this->route(
			'/assignments/(?P<item>\d+)/tries',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'tries' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'item' => Args::id( __( 'Curriculum item ID.', 'rooster-lms' ) ) ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'item' => Args::id( __( 'Curriculum item ID.', 'rooster-lms' ) ) ),
				),
			)
		);
		$this->route(
			'/submissions/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'id' => Args::id( __( 'Submission ID.', 'rooster-lms' ) ) ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'     => Args::id( __( 'Submission ID.', 'rooster-lms' ) ),
						'body'   => array(
							'description' => __( 'The answer (HTML).', 'rooster-lms' ),
							'type'        => 'string',
							'default'     => '',
						),
						'files'  => $files,
						'submit' => Args::boolean( __( 'Hand the answer in.', 'rooster-lms' ), false ),
					),
				),
			)
		);
		$this->route(
			'/submissions/(?P<id>\d+)/files',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_file' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'id' => Args::id( __( 'Submission ID.', 'rooster-lms' ) ) ),
				),
			)
		);
		$this->route(
			'/submissions/(?P<id>\d+)/files/(?P<file>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'file' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'   => Args::id( __( 'Submission ID.', 'rooster-lms' ) ),
						'file' => Args::id( __( 'Attachment ID.', 'rooster-lms' ) ),
					),
				),
			)
		);
		$this->route(
			'/submissions/(?P<id>\d+)/grade',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'grade' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'          => Args::id( __( 'Submission ID.', 'rooster-lms' ) ),
						'passed'      => array(
							'description' => __( 'Passed (true) or not (false); absent: the score and the pass mark decide.', 'rooster-lms' ),
							'type'        => 'boolean',
						),
						'score'       => array(
							'description' => __( 'Score in percent.', 'rooster-lms' ),
							'type'        => 'number',
							'minimum'     => 0,
							'maximum'     => 100,
						),
						'feedback'    => array(
							'type'    => 'string',
							'default' => '',
						),
						'staff_files' => $files,
					),
				),
			)
		);
		$this->route(
			'/submissions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'queue' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'course'   => Args::integer( __( 'Course ID (0 = every course).', 'rooster-lms' ), 0, null, 0 ),
						'all'      => Args::boolean( __( 'Every handed-in try, graded ones included.', 'rooster-lms' ), false ),
						'page'     => Args::page(),
						'per_page' => Args::per_page( 20 ),
					),
				),
			)
		);
		$this->route(
			'/units/(?P<unit>\d+)/assignment',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'settings' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array( 'unit' => Args::id( __( 'Unit ID.', 'rooster-lms' ) ) ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'unit'           => Args::id( __( 'Unit ID.', 'rooster-lms' ) ),
						'tries'          => Args::integer( __( 'Tries per course round (0 = unlimited).', 'rooster-lms' ), 0, 65535, 0 ),
						'time_limit_sec' => Args::integer( __( 'Time limit of a try in seconds (0 = none).', 'rooster-lms' ), 0, 30 * DAY_IN_SECONDS, 0 ),
						'pass_percent'   => Args::integer( __( 'Pass mark of a score in percent (-1 = the grader decides).', 'rooster-lms' ), -1, 100, -1 ),
						'retake_reset'   => Args::boolean( __( 'Each try gets the full time limit.', 'rooster-lms' ), false ),
					),
				),
			)
		);
	}

	public function can_author( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'edit_rooster_lessons' );
	}

	public function tries( \WP_REST_Request $request ) {
		return $this->run( $request, static fn(): \WP_REST_Response => self::no_store( Services::assignments()->state( self::user(), self::int( $request, 'item' ) ) ) );
	}

	public function start( \WP_REST_Request $request ) {
		return $this->run( $request, static fn(): \WP_REST_Response => self::no_store( Services::assignments()->start( self::user(), self::int( $request, 'item' ), Actor::learner( self::user() ) ), 201 ) );
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run( $request, static fn(): \WP_REST_Response => self::no_store( Services::assignments()->view( self::int( $request, 'id' ), self::user() ) ) );
	}

	public function save( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => self::no_store( Services::assignments()->save( self::int( $request, 'id' ), (string) $request->get_param( 'body' ), (array) $request->get_param( 'files' ), (bool) $request->get_param( 'submit' ), Actor::learner( self::user() ) ) )
		);
	}

	public function upload_file( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id      = self::int( $request, 'id' );
				$user    = self::user();
				$row     = Services::assignments()->get_row( $id );
				$learner = null !== $row && (int) $row['user_id'] === $user;
				if ( null === $row ) {
					return Errors::not_found();
				}
				if ( ! $learner && ! Services::assignments()->can_grade( $user, $row ) ) {
					return Errors::forbidden();
				}
				$max   = $learner ? max( (int) Settings::get( 'assignment_max_file_mb' ), (int) Settings::get( 'assignment_media_max_mb' ) ) * MB_IN_BYTES : wp_max_upload_size();
				$file    = self::upload( $request, 'file', $max, AssignmentService::upload_extensions( $learner ) );
				if ( $file instanceof \WP_Error ) {
					return $file;
				}
				$stored = Services::assignments()->upload( $id, $file['path'], $file['name'], $learner ? Actor::learner( $user ) : Actor::admin( $user ) );
				return self::no_store( $stored + array( 'url' => \RoosterLMS\Live\Lesson\Links::submission_file( $id, (int) $stored['id'] ) ), 201 );
			}
		);
	}

	public function file( \WP_REST_Request $request ) {
		$a = SubmissionFiles::resolve( self::int( $request, 'id' ), self::int( $request, 'file' ), self::user() );
		if ( 200 !== $a['status'] ) {
			return Errors::not_found();
		}
		$plan = RangeStreamer::plan( (int) filesize( $a['file'] ), (string) $request->get_header( 'range' ), $a['mime'], $a['name'], false );
		$path = $a['file'];
		return $this->deliver(
			static function ( $out ) use ( $path, $plan ): void {
				if ( null === $out ) {
					RangeStreamer::send( $path, $plan );
					return;
				}
				RangeStreamer::copy_file( $path, $out, $plan );
			}
		);
	}

	public function grade( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => self::no_store(
				Services::assignments()->grade(
					self::int( $request, 'id' ),
					$request->has_param( 'passed' ) ? (bool) $request->get_param( 'passed' ) : null,
					$request->has_param( 'score' ) ? (float) $request->get_param( 'score' ) : null,
					(string) $request->get_param( 'feedback' ),
					(array) $request->get_param( 'staff_files' ),
					Actor::admin( self::user() )
				)
			)
		);
	}

	public function queue( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => self::no_store( Services::assignments()->queue( self::user(), self::int( $request, 'course' ), (bool) $request->get_param( 'all' ), max( 1, self::int( $request, 'page' ) ), max( 1, self::int( $request, 'per_page' ) ) ) )
		);
	}

	public function settings( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$unit = self::int( $request, 'unit' );
				$row  = Services::unit_repo()->get_many( array( $unit ) )[ $unit ] ?? null;
				if ( null === $row || \RoosterLMS\Content\UnitType::ASSIGNMENT !== $row->type ) {
					\RoosterLMS\Domain\DomainError::raise( \RoosterLMS\Domain\ErrorCode::NOT_FOUND );
				}
				\RoosterLMS\Domain\Authorize::edit_post( Actor::admin( self::user() ), (int) $row->home_post_id );
				return Services::assignments()->settings( $unit );
			}
		);
	}

	public function save_settings( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): array {
				$unit  = self::int( $request, 'unit' );
				$tries = self::int( $request, 'tries' );
				$limit = self::int( $request, 'time_limit_sec' );
				$pass  = self::int( $request, 'pass_percent' );
				Services::assignments()->save_settings( $unit, $tries > 0 ? $tries : null, $limit > 0 ? $limit : null, $pass >= 0 ? $pass : null, (bool) $request->get_param( 'retake_reset' ), Actor::admin( self::user() ) );
				return Services::assignments()->settings( $unit );
			}
		);
	}
}
