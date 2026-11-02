<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Messages\Reminders;
use RoosterLMS\Messages\ScopeType;
use RoosterLMS\Messages\TemplateService;

defined( 'ABSPATH' ) || exit;

final class RemindersController extends Controller {

	public function register_routes(): void {
		$put = array(
			'inherited' => array(
				'type'        => 'array',
				'maxItems'    => 50,
				'description' => __( 'The inherited reminders with their switch here: [{id, enabled}].', 'rooster-lms' ),
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'enabled' => array( 'type' => 'boolean' ),
					),
				),
			),
			'own'       => array(
				'type'        => 'array',
				'maxItems'    => Reminders::MAX_OWN,
				'description' => __( 'This course\'s or lesson\'s own reminders (rows left out are deleted).', 'rooster-lms' ),
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'           => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'side'         => array(
							'type' => 'string',
							'enum' => array( 'learner', 'staff' ),
						),
						'timing'       => array(
							'type' => 'string',
							'enum' => array( 'before', 'after', 'at_time' ),
						),
						'offset_min'   => array(
							'type'    => 'integer',
							'minimum' => -525600,
							'maximum' => 525600,
						),
						'at_time'      => array(
							'type'    => 'string',
							'pattern' => '^(|([01][0-9]|2[0-3]):[0-5][0-9])$',
						),
						'min_lead_min' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 10080,
						),
						'enabled'      => array( 'type' => 'boolean' ),
						'only_this'    => array( 'type' => 'boolean' ),
						'staff_roles'  => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => array( 'trainers', 'managers', 'admins' ),
							),
						),
						'name'         => array(
							'type'      => 'string',
							'maxLength' => 190,
						),
						'subject'      => array(
							'type'      => 'string',
							'maxLength' => TemplateService::MAX_SUBJECT,
						),
						'body'         => array(
							'type'      => 'string',
							'maxLength' => TemplateService::MAX_BODY,
						),
					),
				),
			),
		);
		foreach ( array(
			'/lessons/(?P<id>\d+)/reminders' => 'lesson',
			'/courses/(?P<id>\d+)/reminders' => 'course',
		) as $path => $scope ) {
			$this->route(
				$path,
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( $this, 'get_' . $scope ),
						'permission_callback' => array( $this, 'editor_' . $scope ),
						'args'                => array( 'id' => Args::id( __( 'Course or lesson (unit) ID.', 'rooster-lms' ) ) ),
					),
					array(
						'methods'             => 'PUT',
						'callback'            => array( $this, 'put_' . $scope ),
						'permission_callback' => array( $this, 'editor_' . $scope ),
						'args'                => array( 'id' => Args::id( __( 'Course or lesson (unit) ID.', 'rooster-lms' ) ) ) + $put,
					),
				)
			);
		}
	}

	public function editor_course( \WP_REST_Request $request ) {
		return $this->editor( ScopeType::COURSE, self::int( $request, 'id' ) );
	}

	public function editor_lesson( \WP_REST_Request $request ) {
		return $this->editor( ScopeType::LESSON, self::int( $request, 'id' ) );
	}

	private function editor( ScopeType $type, int $id ) {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		if ( ScopeType::COURSE === $type ) {
			$course = Services::course_repo()->get( $id );
			if ( null === $course ) {
				return Errors::not_found();
			}
			return current_user_can( TemplateService::CAP ) || current_user_can( 'edit_post', $course->home_post_id ) ? true : Errors::forbidden();
		}
		$unit = Services::unit_repo()->get_many( array( $id ) )[ $id ] ?? null;
		if ( null === $unit ) {
			return Errors::not_found();
		}
		if ( current_user_can( TemplateService::CAP ) || ( (int) $unit->home_post_id > 0 && current_user_can( 'edit_post', (int) $unit->home_post_id ) ) ) {
			return true;
		}
		$course = Services::course_repo()->get( Reminders::course_of( ScopeType::LESSON, $id ) );
		return null !== $course && current_user_can( 'edit_post', $course->home_post_id ) ? true : Errors::forbidden();
	}

	public function get_course( \WP_REST_Request $request ) {
		return $this->read( $request, ScopeType::COURSE );
	}

	public function get_lesson( \WP_REST_Request $request ) {
		return $this->read( $request, ScopeType::LESSON );
	}

	public function put_course( \WP_REST_Request $request ) {
		return $this->write( $request, ScopeType::COURSE );
	}

	public function put_lesson( \WP_REST_Request $request ) {
		return $this->write( $request, ScopeType::LESSON );
	}

	private function read( \WP_REST_Request $request, ScopeType $type ) {
		return $this->run( $request, static fn(): \WP_REST_Response => self::no_store( Reminders::state( $type, self::int( $request, 'id' ) ) ) );
	}

	private function write( \WP_REST_Request $request, ScopeType $type ) {
		$input = array();
		foreach ( array( 'inherited', 'own' ) as $part ) {
			if ( is_array( $request->get_param( $part ) ) ) {
				$input[ $part ] = $request->get_param( $part );
			}
		}
		return $this->run(
			$request,
			static fn(): \WP_REST_Response => self::no_store( Reminders::save( $type, self::int( $request, 'id' ), $input, Actor::admin( self::user() ) ) )
		);
	}
}
