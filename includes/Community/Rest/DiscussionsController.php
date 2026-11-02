<?php

namespace RoosterLMS\Community\Rest;

use RoosterLMS\Community\CourseFacts;
use RoosterLMS\Community\DiscussionState;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class DiscussionsController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$states = array_merge( array( '' ), array_map( static fn( DiscussionState $s ): string => $s->slug(), DiscussionState::cases() ) );
		$body   = array(
			'description'       => __( 'The text (limited HTML).', 'rooster-lms' ),
			'type'              => 'string',
			'maxLength'         => 20000,
			'validate_callback' => 'rest_validate_request_arg',
		);
		$this->route(
			'/courses/(?P<course_id>\d+)/discussions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_read_course' ),
					'args'                => array(
						'unit_id'  => Args::optional_id( __( 'Lesson (0 = every lesson of the course).', 'rooster-lms' ) ),
						'state'    => Args::choice( $states, '', __( 'State filter (staff).', 'rooster-lms' ) ),
						'page'     => Args::page(),
						'per_page' => Args::per_page( 20 ),
						'lang'     => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_read_course' ),
					'args'                => array(
						'unit_id'   => Args::optional_id( __( 'Lesson of a new question.', 'rooster-lms' ) ),
						'parent_id' => Args::optional_id( __( 'The question a reply answers (0 = a new question).', 'rooster-lms' ) ),
						'body'      => array_merge( $body, array( 'required' => true ) ),
						'private'   => array(
							'description' => __( 'A question only its author and the course staff read (where the course allows it).', 'rooster-lms' ),
							'type'        => 'boolean',
							'default'     => false,
						),
						'lang'      => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/discussions/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'body'      => $body,
						'state'     => Args::choice( array_values( array_diff( $states, array( DiscussionState::EXTERNAL->slug() ) ) ), '', __( 'New state (staff).', 'rooster-lms' ) ),
						'pinned'    => array(
							'description' => __( 'Pinned at the top (staff; questions).', 'rooster-lms' ),
							'type'        => 'boolean',
						),
						'is_answer' => array(
							'description' => __( 'Marked as the answer (staff; replies).', 'rooster-lms' ),
							'type'        => 'boolean',
						),
						'lang'      => Args::lang(),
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

	public function can_read_course( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$course = (int) $request['course_id'];
		if ( ! CourseFacts::exists( $course ) ) {
			return Errors::not_found();
		}
		return CourseFacts::is_member( self::user(), $course ) ? true : Errors::forbidden();
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$state = DiscussionState::from_slug( (string) $request['state'] );
				$out   = Services::discussions()->questions( self::user(), (int) $request['course_id'], (int) $request['unit_id'], (int) $request['page'], (int) $request['per_page'], $state );
				$res   = self::paged( array( 'items' => $out['items'] ), $out['total'], (int) $request['per_page'] );
				$res->header( 'Cache-Control', 'no-store, private, max-age=0' );
				return $res;
			}
		);
	}

	public function create( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$row = Services::discussions()->post( self::user(), (int) $request['course_id'], (int) $request['unit_id'], (int) $request['parent_id'], (string) $request['body'], $lang, (bool) $request['private'] );
				return self::no_store( Services::discussions()->shape( array( $row ), self::user() )[0], 201 );
			}
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$thread = Services::discussions()->thread( self::user(), (int) $request['id'] );
				return null === $thread ? Errors::not_found() : self::no_store( $thread );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id      = (int) $request['id'];
				$service = Services::discussions();
				$row     = $service->get( $id );
				if ( null === $row || ! $service->can_read( self::user(), $row ) ) {
					return Errors::not_found();
				}
				if ( null !== $request['body'] && '' !== (string) $request['body'] ) {
					$row = $service->edit( self::user(), $id, (string) $request['body'] );
				}
				$state     = DiscussionState::from_slug( (string) $request['state'] );
				$pinned    = null === $request['pinned'] ? null : (bool) $request['pinned'];
				$is_answer = null === $request['is_answer'] ? null : (bool) $request['is_answer'];
				if ( null !== $state || null !== $pinned || null !== $is_answer ) {
					$row = $service->moderate( self::user(), $id, $state, $pinned, $is_answer );
				}
				return self::no_store( $service->shape( array( $row ), self::user() )[0] );
			}
		);
	}

	public function destroy( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$service = Services::discussions();
				$row     = $service->get( (int) $request['id'] );
				if ( null === $row || ! $service->can_read( self::user(), $row ) ) {
					return Errors::not_found();
				}
				$own = (int) $row['user_id'] === self::user();
				if ( ! $own && ! CourseFacts::is_staff( self::user(), (int) $row['course_id'] ) ) {
					DomainError::raise( ErrorCode::FORBIDDEN );
				}
				$service->set( (int) $row['id'], DiscussionState::TRASHED );
				return self::no_store( array( 'deleted' => true ) );
			}
		);
	}
}
