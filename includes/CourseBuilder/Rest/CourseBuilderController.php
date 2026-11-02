<?php

namespace RoosterLMS\CourseBuilder\Rest;

use RoosterLMS\CourseBuilder\Access;
use RoosterLMS\CourseBuilder\Boot;
use RoosterLMS\CourseBuilder\PublishChecks;
use RoosterLMS\CourseBuilder\Tabs;
use RoosterLMS\CourseBuilder\Lessons\CurriculumData;
use RoosterLMS\CourseBuilder\Lessons\MaterialSearch;
use RoosterLMS\CourseBuilder\Lessons\Placer;
use RoosterLMS\CourseBuilder\Lessons\UnitFactory;
use RoosterLMS\CourseBuilder\Lessons\UnitPane;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class CourseBuilderController extends Controller {

	public const ROUTES = array(
		'/courses/(?P<id>\d+)/builder/(?P<tab>[a-z][a-z0-9_-]{0,31})' => array( 'GET' ),
		'/courses/(?P<id>\d+):publish'   => array( 'POST' ),
		'/units/(?P<id>\d+)/builder'     => array( 'GET' ),
		'/courses/(?P<id>\d+)/units'     => array( 'POST' ),
		'/courses/(?P<id>\d+)/items:add' => array( 'POST' ),
		'/units:search'                  => array( 'GET' ),
	);

	public const NOT_BUILT = 'rooster_lms_not_built';

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$course = Args::id( __( 'Course ID.', 'rooster-lms' ) );
		$key    = static fn( string $description, bool $required ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'string',
				'pattern'     => $required ? '^[a-z][a-z0-9_-]{0,31}$' : '^([a-z][a-z0-9_-]{0,31})?$',
			) + ( $required ? array( 'required' => true ) : array( 'default' => '' ) )
		);
		$this->route(
			'/courses/(?P<id>\d+)/builder/(?P<tab>[a-z][a-z0-9_-]{0,31})',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'tab' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'   => $course,
						'tab'  => $key( __( 'Builder tab (curriculum, sequencing, settings, pricing, faq, notice, reviews, qa, or an add-on\'s).', 'rooster-lms' ), true ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+):publish',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'publish' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'      => $course,
						'dry_run' => Args::boolean( __( 'Only run the publish checks.', 'rooster-lms' ), false ),
						'lang'    => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/units/(?P<id>\d+)/builder',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'unit' ),
					'permission_callback' => array( $this, 'can_edit_unit' ),
					'args'                => array(
						'id'   => Args::id( __( 'Unit ID.', 'rooster-lms' ) ),
						'lang' => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/units',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_unit' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'         => $course,
						'kind'       => $key( __( 'Lesson kind of the new unit (text, video, audio, pdf, stream, live, quiz, assignment, or an add-on\'s).', 'rooster-lms' ), true ),
						'title'      => Args::schema(
							array(
								'description' => __( 'Title of the new unit.', 'rooster-lms' ),
								'type'        => 'string',
								'maxLength'   => 200,
								'required'    => true,
							)
						),
						'section_id' => Args::optional_id( __( 'Section to place it in (0 = none).', 'rooster-lms' ) ),
						'position'   => Args::integer( __( 'Position in the section (0 = first; past the end = last).', 'rooster-lms' ), 0, null, 0 ),
						'rev'        => self::rev_arg(),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/courses/(?P<id>\d+)/items:add',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_items' ),
					'permission_callback' => array( $this, 'can_build' ),
					'args'                => array(
						'id'         => $course,
						'unit_ids'   => Args::id_set( __( 'Existing units to add, in order.', 'rooster-lms' ), 100, true ),
						'section_id' => Args::optional_id( __( 'Section to add them to (0 = none).', 'rooster-lms' ) ),
						'position'   => Args::integer( __( 'Position in the section (0 = first; past the end = last).', 'rooster-lms' ), 0, null, 0 ),
						'rev'        => self::rev_arg(),
						'lang'       => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/units:search',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'search_units' ),
					'permission_callback' => array( $this, 'can_author' ),
					'args'                => array(
						'q'             => Args::search(),
						'kind'          => $key( __( 'Lesson kind filter (empty = every kind).', 'rooster-lms' ), false ),
						'not_in_course' => Args::optional_id( __( 'Leave out the units of this course (0 = none).', 'rooster-lms' ) ),
						'page'          => Args::page(),
						'lang'          => Args::lang(),
					),
				),
			)
		);
	}

	private static function rev_arg(): array {
		return Args::schema(
			array(
				'description' => __( 'The revision the change is based on (hex; empty = none).', 'rooster-lms' ),
				'type'        => 'string',
				'pattern'     => '^([0-9a-f]{16,64})?$',
				'default'     => '',
			)
		);
	}

	public function can_build( \WP_REST_Request $request ) {
		return Access::rest( Access::check( self::int( $request, 'id' ), self::user() ) );
	}

	public function can_author( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( Access::PAGE_CAP );
	}

	public function can_edit_unit( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$id   = self::int( $request, 'id' );
		$unit = Services::unit_repo()->get_many( array( $id ) )[ $id ] ?? null;
		if ( null === $unit || (int) $unit->home_post_id <= 0 ) {
			return Errors::not_found();
		}
		return current_user_can( 'edit_post', $unit->home_post_id ) ? true : Errors::forbidden();
	}

	public function tab( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$tab    = Tabs::canonical( self::str( $request, 'tab' ) );
				$course = Services::course_repo()->get( self::int( $request, 'id' ) );
				if ( null === $course || '' === $tab ) {
					return Errors::not_found();
				}
				return self::no_store( Tabs::read( $course, $tab, Boot::language( $lang ), self::user() ) );
			}
		);
	}

	public function publish( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$course = Services::course_repo()->get( self::int( $request, 'id' ) );
				$post   = null === $course ? null : get_post( $course->home_post_id );
				if ( null === $course || null === $post ) {
					return Errors::not_found();
				}
				$user   = self::user();
				$result = PublishChecks::publish( $course, $post, $user, (bool) $request->get_param( 'dry_run' ) );
				if ( array() !== PublishChecks::blocking( $result['checks'] ) ) {
					return new \WP_Error(
						PublishChecks::REFUSED,
						__( 'The course is not ready to publish yet.', 'rooster-lms' ),
						array(
							'status' => 422,
							'checks' => $result['checks'],
						)
					);
				}
				$course = Services::course_repo()->get( $course->id ) ?? $course;
				return self::no_store( $result + array( 'course' => Boot::header( $course, Boot::language( $lang ), $user ) ) );
			}
		);
	}

	public static function not_built(): \WP_Error {
		return new \WP_Error( self::NOT_BUILT, __( 'This part of the Designer is not available yet.', 'rooster-lms' ), array( 'status' => 501 ) );
	}

	private static function stale_curriculum( string $rev ): \WP_Error {
		return new \WP_Error(
			\RoosterLMS\Rest\CurriculumController::STALE,
			__( 'The curriculum was changed elsewhere since you opened it. Reload it and make your change again.', 'rooster-lms' ),
			array(
				'status' => 409,
				'rev'    => $rev,
			)
		);
	}

	public function unit( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id   = self::int( $request, 'id' );
				$unit = Services::unit_repo()->get_many( array( $id ) )[ $id ] ?? null;
				if ( null === $unit ) {
					return Errors::not_found();
				}
				return self::no_store( UnitPane::read( $unit, Boot::language( self::str( $request, 'lang' ) ), self::user() ) );
			}
		);
	}

	public function create_unit( \WP_REST_Request $request ) {
		$kind = self::str( $request, 'kind' );
		if ( ! UnitFactory::can_create( $kind, self::user() ) ) {
			return Errors::forbidden();
		}
		return $this->run(
			$request,
			static function () use ( $request, $kind ) {
				$course = self::int( $request, 'id' );
				$stale  = '';
				$made   = UnitFactory::create( $course, $kind, self::str( $request, 'title' ), self::int( $request, 'section_id' ), self::int( $request, 'position' ), self::str( $request, 'rev' ), Actor::admin( self::user() ), $stale );
				if ( '' !== $stale ) {
					return self::stale_curriculum( $stale );
				}
				return self::no_store(
					array(
						'unit_id'    => $made[0],
						'item_id'    => $made[1],
						'post_id'    => $made[2],
						'kind'       => $kind,
						'curriculum' => CurriculumData::shape( $course, Boot::language( self::str( $request, 'lang' ) ), self::user() ),
					),
					201
				);
			}
		);
	}

	public function add_items( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$course = self::int( $request, 'id' );
				$stale  = '';
				$placed = Placer::place( $course, array_map( 'intval', self::values( $request, 'unit_ids' ) ), self::int( $request, 'section_id' ), self::int( $request, 'position' ), self::str( $request, 'rev' ), Actor::admin( self::user() ), $stale );
				if ( '' !== $stale ) {
					return self::stale_curriculum( $stale );
				}
				$added = array();
				foreach ( $placed as $unit_id => $item_id ) {
					$added[] = array(
						'unit_id' => (int) $unit_id,
						'item_id' => (int) $item_id,
					);
				}
				return self::no_store(
					array(
						'added'      => $added,
						'curriculum' => CurriculumData::shape( $course, Boot::language( self::str( $request, 'lang' ) ), self::user() ),
					),
					201
				);
			}
		);
	}

	public function search_units( \WP_REST_Request $request ) {
		$user   = self::user();
		$course = self::int( $request, 'not_in_course' );
		$course = $course > 0 && Access::OK === Access::check( $course, $user ) ? $course : 0;
		return $this->run(
			$request,
			static function () use ( $request, $user, $course ) {
				return self::no_store( MaterialSearch::search( self::str( $request, 'q' ), self::str( $request, 'kind' ), $course, max( 1, self::int( $request, 'page' ) ), Boot::language( self::str( $request, 'lang' ) ), $user ) );
			}
		);
	}
}
