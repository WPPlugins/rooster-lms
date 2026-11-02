<?php

namespace RoosterLMS\Community\Rest;

use RoosterLMS\Community\CourseFacts;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class ReviewsController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$states = array_merge( array( '' ), array_map( static fn( ReviewState $s ): string => $s->slug(), ReviewState::cases() ) );
		$this->route(
			'/courses/(?P<course_id>\d+)/reviews',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'state'    => Args::choice( $states, '', __( 'State filter (staff).', 'rooster-lms' ) ),
						'page'     => Args::page(),
						'per_page' => Args::per_page( 20 ),
						'lang'     => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'rating' => Args::integer( __( 'Stars (1 to 5).', 'rooster-lms' ), 1, 5, null ),
						'title'  => array(
							'description'       => __( 'Title.', 'rooster-lms' ),
							'type'              => 'string',
							'maxLength'         => 190,
							'default'           => '',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'body'   => array(
							'description'       => __( 'The text (limited HTML).', 'rooster-lms' ),
							'type'              => 'string',
							'maxLength'         => 20000,
							'default'           => '',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'lang'   => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<course_id>\d+)/reviews/mine',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'mine' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
		$this->route(
			'/courses/(?P<course_id>\d+)/reviews/summary',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'summary' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
		$this->route(
			'/reviews/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_moderate' ),
					'args'                => array(
						'state' => Args::choice( $states, '', __( 'New state (staff).', 'rooster-lms' ) ),
						'reply' => array(
							'description'       => __( 'The staff\'s reply (empty = remove it).', 'rooster-lms' ),
							'type'              => 'string',
							'maxLength'         => 20000,
							'validate_callback' => 'rest_validate_request_arg',
						),
						'lang'  => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
	}

	public function can_view( \WP_REST_Request $request ): bool|\WP_Error {
		$course = (int) $request['course_id'];
		if ( ! CourseFacts::exists( $course ) ) {
			return Errors::not_found();
		}
		if ( Services::gate()->can_view_course( self::user(), $course )->allowed ) {
			return true;
		}
		return self::user() > 0 ? Errors::forbidden() : Errors::not_logged_in();
	}

	public function can_moderate( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$row = Services::reviews()->get( (int) $request['id'] );
		if ( null === $row ) {
			return Errors::not_found();
		}
		return CourseFacts::is_staff( self::user(), (int) $row['course_id'] ) ? true : Errors::forbidden();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = (int) $request['course_id'];
				$state  = ReviewState::from_slug( (string) $request['state'] );
				if ( null !== $state && ReviewState::APPROVED !== $state && ! CourseFacts::is_staff( self::user(), $course ) ) {
					return Errors::forbidden();
				}
				$out = Services::reviews()->list( $course, (int) $request['page'], (int) $request['per_page'], $state, self::user() );
				return self::paged( array( 'items' => $out['items'] ), $out['total'], (int) $request['per_page'] );
			}
		);
	}

	public function submit( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$row = Services::reviews()->submit( self::user(), (int) $request['course_id'], (int) $request['rating'], (string) $request['title'], (string) $request['body'], $lang );
				return self::no_store( Services::reviews()->shape( array( $row ), self::user() )[0] );
			}
		);
	}

	public function mine( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = (int) $request['course_id'];
				$row    = Services::reviews()->of_user( self::user(), $course );
				$why    = Services::reviews()->refusal( self::user(), $course );
				return self::no_store(
					array(
						'review'   => null === $row ? null : Services::reviews()->shape( array( $row ), self::user() )[0],
						'can_post' => '' === $why,
						'reason'   => $why,
					)
				);
			}
		);
	}

	public function summary( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static fn() => Services::reviews()->summary( (int) $request['course_id'] )
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$state = ReviewState::from_slug( (string) $request['state'] );
				$reply = null === $request['reply'] ? null : (string) $request['reply'];
				$row   = Services::reviews()->moderate( self::user(), (int) $request['id'], $state, $reply );
				return self::no_store( Services::reviews()->shape( array( $row ), self::user() )[0] );
			}
		);
	}

	public function destroy( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				Services::reviews()->delete( self::user(), (int) $request['id'] );
				return self::no_store( array( 'deleted' => true ) );
			}
		);
	}
}
