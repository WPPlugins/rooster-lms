<?php

namespace RoosterLMS\CourseInfo\Rest;

use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\CourseInfo\CoursePointKind;
use RoosterLMS\CourseInfo\CourseTextKind;
use RoosterLMS\CourseInfo\PageTemplates;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class CourseDetailsController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$id      = Args::id( __( 'Course ID.', 'rooster-lms' ) );
		$string  = static fn( string $description, int $max ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'maxLength'   => $max,
			)
		);
		$integer = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'integer',
				'minimum'     => 0,
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/details',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'catalogue_reader' ),
					'args'                => array(
						'id'   => $id,
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'id'                   => $id,
						'level_id'             => $integer( __( 'Course level ID (0 = none).', 'rooster-lms' ) ),
						'badge_id'             => $integer( __( 'Course badge ID (0 = none).', 'rooster-lms' ) ),
						'badge_from'           => $string( __( 'Badge shown from (UTC Y-m-d H:i:s or ISO 8601; empty = now).', 'rooster-lms' ), 40 ),
						'badge_until'          => $string( __( 'Badge shown until (UTC; empty = no end).', 'rooster-lms' ), 40 ),
						'launch'               => $string( __( 'Launch of a coming-soon course (UTC; empty = none).', 'rooster-lms' ), 40 ),
						'is_featured'          => Args::schema(
							array(
								'description' => __( 'Featured in the catalogue.', 'rooster-lms' ),
								'type'        => 'boolean',
							)
						),
						'coming_soon'          => Args::schema(
							array(
								'description' => __( 'Coming-soon flags.', 'rooster-lms' ),
								'type'        => 'array',
								'items'       => array(
									'type' => 'string',
									'enum' => array_map( static fn( ComingSoonFlag $f ): string => $f->slug(), ComingSoonFlag::cases() ),
								),
							)
						),
						'page_template'        => Args::schema(
							array(
								'description' => __( 'Course page template key (empty = the category\'s, else the default).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 64,
								'pattern'     => '^[a-z0-9_-]*$',
							)
						),
						'qa_mode'              => Args::optional_integer( __( 'Lesson Q&A of the course: 0 the site default, 1 off, 2 open, 3 first post held, 4 every post held, 5 instructor-led.', 'rooster-lms' ), 0, \RoosterLMS\CourseBuilder\Settings\CourseModes::QA_MAX ),
						'reviews_mode'         => Args::optional_integer( __( 'Reviews of the course: 0 the site default, 1 off, 2 on.', 'rooster-lms' ), 0, 2 ),
						'code'                 => $string( __( 'Course code (the same in every language; empty = none).', 'rooster-lms' ), \RoosterLMS\CourseInfo\CourseDetails::CODE_MAX ),
						'length_minutes'       => Args::optional_integer( __( 'Length of the course in minutes (0 = not given).', 'rooster-lms' ), 0, \RoosterLMS\CourseInfo\CourseDetails::LENGTH_MAX ),
						'duration_label'       => $string( __( 'Stated duration.', 'rooster-lms' ), 100 ),
						'video_duration_label' => $string( __( 'Stated video duration.', 'rooster-lms' ), 100 ),
						'texts'                => array(
							'description'       => __( 'Texts by field (about, notice, coming_soon, certificate_info, access_devices, subtitle); empty deletes.', 'rooster-lms' ),
							'type'              => 'object',
							'validate_callback' => array( self::class, 'validate_texts' ),
						),
						'points'               => array(
							'description'       => __( 'Point lists by kind (learn, requirements, audience, includes).', 'rooster-lms' ),
							'type'              => 'object',
							'validate_callback' => array( self::class, 'validate_points' ),
						),
						'lang'                 => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/categories/(?P<id>\d+)/page-template',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'category_template' ),
					'permission_callback' => array( $this, 'can_categories' ),
					'args'                => array(
						'id'   => Args::id( __( 'Category ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'set_category_template' ),
					'permission_callback' => array( $this, 'can_categories' ),
					'args'                => array(
						'id'            => Args::id( __( 'Category ID.', 'rooster-lms' ) ),
						'page_template' => Args::schema(
							array(
								'description' => __( 'Default course page template of the category\'s courses (empty = none).', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 64,
								'pattern'     => '^[a-z0-9_-]*$',
								'required'    => true,
							)
						),
						'lang'          => Args::lang(),
					),
				),
			)
		);
	}

	public function can_categories( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'manage_rooster_lms_categories' );
	}

	public static function validate_texts( $value ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'texts must be an object.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		foreach ( $value as $field => $html ) {
			if ( null === CourseTextKind::from_field( (string) $field ) || ! is_string( $html ) ) {
				return new \WP_Error( 'rest_invalid_param', __( 'texts holds an unknown field.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	public static function validate_points( $value ) {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'points must be an object.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		foreach ( $value as $kind => $list ) {
			if ( null === CoursePointKind::from_slug( (string) $kind ) || ! is_array( $list ) ) {
				return new \WP_Error( 'rest_invalid_param', __( 'points holds an unknown kind.', 'rooster-lms' ), array( 'status' => 400 ) );
			}
		}
		return true;
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id     = self::int( $request, 'id' );
				$course = Services::course_repo()->get( $id );
				if ( null === $course || ( ! Services::gate()->can_view_course( self::user(), $id )->allowed && ! Services::course_details()->can_edit( $id, self::user() ) ) ) {
					return Errors::not_found();
				}
				return Services::course_details()->shape( $course, $lang );
			}
		);
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$id      = self::int( $request, 'id' );
				$user    = self::user();
				$details = Services::course_details();
				if ( null === Services::course_repo()->get( $id ) ) {
					return Errors::not_found();
				}
				if ( ! $details->can_edit( $id, $user ) ) {
					return Services::gate()->can_view_course( $user, $id )->allowed ? Errors::forbidden() : Errors::not_found();
				}
				$actor = Actor::admin( $user );
				$patch = array();
				foreach ( array( 'level_id', 'badge_id', 'qa_mode', 'reviews_mode', 'length_minutes' ) as $key ) {
					if ( $request->has_param( $key ) ) {
						$patch[ $key ] = self::int( $request, $key );
					}
				}
				foreach ( array( 'badge_from', 'badge_until', 'page_template', 'duration_label', 'video_duration_label', 'code' ) as $key ) {
					if ( $request->has_param( $key ) ) {
						$patch[ $key ] = self::str( $request, $key );
					}
				}
				if ( $request->has_param( 'launch' ) ) {
					$patch['available_from'] = self::str( $request, 'launch' );
				}
				if ( $request->has_param( 'is_featured' ) ) {
					$patch['is_featured'] = (bool) $request->get_param( 'is_featured' );
				}
				if ( $request->has_param( 'coming_soon' ) ) {
					$patch['coming_soon_flags'] = ComingSoonFlag::mask( self::values( $request, 'coming_soon' ) );
				}
				Transaction::run(
					static function () use ( $details, $id, $patch, $actor, $lang, $request ): void {
						$details->update( $id, $patch, $actor, $lang );
						foreach ( (array) $request->get_param( 'texts' ) as $field => $html ) {
							$kind = CourseTextKind::from_field( (string) $field );
							if ( null !== $kind ) {
								$details->set_text( $id, $kind, (string) $html, $actor, $lang );
							}
						}
						foreach ( (array) $request->get_param( 'points' ) as $slug => $list ) {
							$kind = CoursePointKind::from_slug( (string) $slug );
							if ( null !== $kind ) {
								$details->set_points( $id, $kind, (array) $list, $actor, $lang );
							}
						}
					}
				);
				$details->forget();
				Services::course_repo()->forget( array( $id ) );
				return $details->shape( Services::course_repo()->get( $id ), $lang );
			}
		);
	}

	public function category_template( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = self::int( $request, 'id' );
				if ( null === Services::category_repo()->get( $id ) ) {
					return Errors::not_found();
				}
				return array(
					'id'            => $id,
					'page_template' => PageTemplates::of_category( $id ),
				);
			}
		);
	}

	public function set_category_template( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id = self::int( $request, 'id' );
				PageTemplates::set_category( $id, self::str( $request, 'page_template' ), Actor::admin( self::user() ) );
				return array(
					'id'            => $id,
					'page_template' => PageTemplates::of_category( $id ),
				);
			}
		);
	}
}
