<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Attendance\DoorCheckin;

defined( 'ABSPATH' ) || exit;

class DoorController extends Controller {

	public const ROUTES = array(
		'/live/door/(?P<id>\d+)' => array(
			'GET'  => array(
				'people',
				array(
					'search' => array(
						'type'      => 'string',
						'maxLength' => 100,
						'default'   => '',
					),
				),
			),
			'POST' => array(
				'scans',
				array(
					'now'   => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'scans' => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => DoorCheckin::BATCH_MAX,
						'items'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'id'   => array(
									'type'      => 'string',
									'maxLength' => 40,
								),
								'code' => array(
									'type'      => 'string',
									'maxLength' => 2000,
								),
								'at'   => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
							),
							'required'             => array( 'code' ),
							'additionalProperties' => false,
						),
					),
				),
			),
		),
	);

	public function register_routes(): void {
		$lang = Args::lang();
		foreach ( self::ROUTES as $path => $endpoints ) {
			$list = array();
			foreach ( $endpoints as $method => $spec ) {
				$args = array(
					'lang' => $lang,
					'id'   => Args::id( __( 'Occurrence ID.', 'rooster-lms' ) ),
				);
				foreach ( $spec[1] as $name => $arg ) {
					$args[ $name ] = Args::schema( $arg );
				}
				$list[] = array(
					'methods'             => $method,
					'callback'            => array( $this, $spec[0] ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => $args,
				);
			}
			$this->route( $path, $list );
		}
	}

	public function people( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				list( $o, $s, $scope ) = DoorCheckin::context( self::int( $request, 'id' ), self::user() );
				return self::no_store(
					array(
						'counter' => DoorCheckin::counter( $o, $s, $scope ),
						'people'  => DoorCheckin::search( $o, $s, self::str( $request, 'search' ), $scope ),
					)
				);
			}
		);
	}

	public function scans( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$id                    = self::int( $request, 'id' );
				$scans                 = (array) $request->get_param( 'scans' );
				$results               = DoorCheckin::batch( $id, array_values( $scans ), self::user(), self::int( $request, 'now' ) );
				list( $o, $s, $scope ) = DoorCheckin::context( $id, self::user() );
				return self::no_store(
					array(
						'results' => $results,
						'counter' => DoorCheckin::counter( $o, $s, $scope ),
					)
				);
			}
		);
	}
}
