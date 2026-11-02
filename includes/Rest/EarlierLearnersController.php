<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Earlier\EarlierService;
use RoosterLMS\Earlier\Target;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

final class EarlierLearnersController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/courses/(?P<id>\d+)/notify-earlier',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'notify' ),
					'permission_callback' => array( $this, 'course_editor' ),
					'args'                => array(
						'id'       => Args::id( __( 'Course ID.', 'rooster-lms' ) ),
						'unit'     => Args::optional_id( __( 'The new lesson (its unit ID); 0 = the course itself.', 'rooster-lms' ) ),
						'mode'     => Args::choice( array( 'preview', 'send' ), 'preview', __( 'preview: count the people who would get it; send: send it now.', 'rooster-lms' ) ),
						'messages' => Args::schema(
							array(
								'description'          => __( 'The subject and text per language code ({subject, body}); empty fields take the default wording.', 'rooster-lms' ),
								'type'                 => 'object',
								'default'              => array(),
								'maxProperties'        => 20,
								'additionalProperties' => array(
									'type'       => 'object',
									'properties' => array(
										'subject' => array(
											'type'      => 'string',
											'maxLength' => 190,
										),
										'body'    => array(
											'type'      => 'string',
											'maxLength' => 5000,
										),
									),
								),
							)
						),
						'options'  => Args::schema(
							array(
								'description' => __( 'Options for Rooster LMS Pro: segment, send_at (UTC).', 'rooster-lms' ),
								'type'        => 'object',
								'default'     => array(),
								'properties'  => array(
									'segment' => array(
										'type' => 'object',
										'additionalProperties' => array( 'type' => array( 'string', 'integer', 'boolean' ) ),
									),
									'send_at' => array(
										'type'      => 'string',
										'maxLength' => 19,
									),
								),
							)
						),
						'lang'     => Args::lang(),
					),
				),
			)
		);
	}

	public function course_editor( \WP_REST_Request $request ) {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return Errors::not_logged_in();
		}
		$course = Services::course_repo()->get( (int) $request->get_param( 'id' ) );
		if ( null === $course ) {
			return Errors::not_found();
		}
		return current_user_can( 'edit_post', $course->home_post_id ) ? true : Errors::forbidden();
	}

	public function notify( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ): \WP_REST_Response {
				$target  = Target::of( self::int( $request, 'id' ), self::int( $request, 'unit' ) );
				$actor   = Actor::admin( self::user() );
				$options = EarlierService::options( is_array( $request->get_param( 'options' ) ) ? $request->get_param( 'options' ) : array() );
				if ( 'send' === $request->get_param( 'mode' ) ) {
					$messages = is_array( $request->get_param( 'messages' ) ) ? $request->get_param( 'messages' ) : array();
					return self::no_store( EarlierService::send( $target, $messages, $actor, $options ), 201 );
				}
				$preview = EarlierService::preview( $target, $actor, $options );
				$titles  = Services::posts()->titles( \RoosterLMS\Content\ObjectType::COURSE, $preview['course_ids'], $lang );
				$courses = array();
				foreach ( $preview['course_ids'] as $id ) {
					$courses[] = array(
						'id'    => $id,
						'title' => (string) ( $titles[ $id ]['title'] ?? '' ),
					);
				}
				$names = array();
				foreach ( $preview['languages'] as $code ) {
					$names[ $code ] = Names::native_name( $code );
				}
				return self::no_store(
					$preview + array(
						'courses'        => $courses,
						'language_names' => $names,
						'message'        => sprintf(
							/* translators: %s: number of people. */
							_n( '%s person will get this e-mail.', '%s people will get this e-mail.', $preview['count'], 'rooster-lms' ),
							number_format_i18n( $preview['count'] )
						),
					)
				);
			}
		);
	}
}
