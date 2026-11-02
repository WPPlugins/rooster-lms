<?php

namespace RoosterLMS\OnlineTests;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;
use RoosterLMS\Rest\Errors;

defined( 'ABSPATH' ) || exit;

final class OnlineTestsController extends Controller {

	public const ROUTES = array(
		'/quiz-posts/(?P<post>\\d+)/online-test' => array( 'GET', 'PUT' ),
		'/online-tests/(?P<unit>\\d+)/start'     => array( 'POST' ),
	);

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$post = Args::id( __( 'Quiz post ID (any language).', 'rooster-lms' ) );
		$this->route(
			'/quiz-posts/(?P<post>\d+)/online-test',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array( 'post' => $post ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'post'      => $post,
						'available' => Args::schema(
							array(
								'description' => __( 'Available as an online test.', 'rooster-lms' ),
								'type'        => 'boolean',
								'required'    => true,
							)
						),
					),
				),
			)
		);
		$this->route(
			'/online-tests/(?P<unit>\d+)/start',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'unit' => Args::id( __( 'Quiz unit ID.', 'rooster-lms' ) ) ),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		$unit = self::unit( $request );
		if ( Services::online_tests()->can_manage( $unit, self::user() ) ) {
			return true;
		}
		return $unit > 0 && Services::gate()->can_open_unit( self::user(), $unit )->allowed ? Errors::forbidden() : Errors::not_found();
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run( $request, static fn() => self::no_store( self::shape( self::unit( $request ) ) ) );
	}

	public function update( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$unit = self::unit( $request );
				Services::online_tests()->set( $unit, (bool) $request['available'], Actor::admin( self::user() ) );
				return self::no_store( self::shape( $unit ) );
			}
		);
	}

	public function start( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function ( string $lang ) use ( $request ) {
				$start = Services::online_tests()->start( self::user(), (int) $request['unit'], $lang );
				return self::no_store(
					array(
						'attempt_id' => $start->attempt->id,
						'item_id'    => $start->attempt->item_id,
						'resumed'    => $start->resumed,
					),
					201
				);
			}
		);
	}

	private static function unit( \WP_REST_Request $request ): int {
		$post = (int) $request['post'];
		return $post > 0 && PostTypes::QUIZ === get_post_type( $post ) ? Services::courses()->resolve_unit_post( $post ) : 0;
	}

	private static function shape( int $unit ): array {
		$item = Services::online_tests()->item_for_unit( $unit );
		return array(
			'available' => null !== $item,
			'unit_id'   => $unit,
			'item_id'   => null === $item ? 0 : $item->id,
			'course_id' => Services::online_tests()->course_id(),
		);
	}
}
