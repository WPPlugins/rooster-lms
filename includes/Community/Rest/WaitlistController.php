<?php

namespace RoosterLMS\Community\Rest;

use RoosterLMS\Community\CommunitySettings;
use RoosterLMS\Community\CourseFacts;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class WaitlistController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$this->route(
			'/courses/(?P<course_id>\d+)/waitlist',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'join' ),
					'permission_callback' => array( $this, 'can_join' ),
					'args'                => array(
						'email' => array(
							'description'       => __( 'A guest\'s e-mail address.', 'rooster-lms' ),
							'type'              => 'string',
							'maxLength'         => 190,
							'default'           => '',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'lang'  => Args::lang(),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'leave' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'status' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
	}

	public function can_join( \WP_REST_Request $request ) {
		$course = (int) $request['course_id'];
		if ( ! CourseFacts::exists( $course ) ) {
			return Errors::not_found();
		}
		if ( self::user() <= 0 && true !== CommunitySettings::get( 'waitlist_guests' ) ) {
			return Errors::not_logged_in();
		}
		if ( ! Services::gate()->can_view_course( self::user(), $course )->allowed ) {
			return self::user() > 0 ? Errors::forbidden() : Errors::not_logged_in();
		}
		return true;
	}

	public function join( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course = (int) $request['course_id'];
				if ( self::user() > 0 ) {
					Services::waitlist()->join_user( self::user(), $course, $lang );
					return self::no_store(
						array(
							'ok'     => true,
							'joined' => true,
						)
					);
				}
				if ( ! Services::waitlist()->join_guest( (string) $request['email'], $course, $lang ) ) {
					return new \WP_Error( 'rooster_lms_rate_limited', __( 'Too many requests. Try again later.', 'rooster-lms' ), array( 'status' => 429 ) );
				}
				return self::no_store(
					array(
						'ok'      => true,
						'confirm' => true,
					)
				);
			}
		);
	}

	public function leave( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				Services::waitlist()->leave_user( self::user(), (int) $request['course_id'] );
				return self::no_store( array( 'joined' => false ) );
			}
		);
	}

	public function status( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = (int) $request['course_id'];
				$out    = array( 'joined' => Services::waitlist()->has( self::user(), $course ) );
				if ( CourseFacts::is_staff( self::user(), $course ) ) {
					$out['counts'] = Services::waitlist()->counts( $course );
				}
				return self::no_store( $out );
			}
		);
	}
}
