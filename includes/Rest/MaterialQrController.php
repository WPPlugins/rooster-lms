<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Live\MaterialQr\MaterialQrCard;
use RoosterLMS\Live\MaterialQr\MaterialQrKind;
use RoosterLMS\Live\MaterialQr\MaterialQrService;

defined( 'ABSPATH' ) || exit;

class MaterialQrController extends Controller {

	public const ROUTES = array(
		'/material-qr/(?P<kind>course|unit|session)/(?P<id>\d+)' => array( 'GET', 'PUT' ),
	);

	public function register_routes(): void {
		$base = array(
			'kind' => Args::schema(
				array(
					'description' => __( 'What the code opens: a live course, a live lesson or a standalone session.', 'rooster-lms' ),
					'type'        => 'string',
					'enum'        => array( 'course', 'unit', 'session' ),
					'required'    => true,
				)
			),
			'id'   => Args::id( __( 'Course, lesson unit or session ID.', 'rooster-lms' ) ),
			'lang' => Args::lang(),
		);
		$this->route(
			array_key_first( self::ROUTES ),
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'read' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $base,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'write' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => $base + array( 'on' => Args::boolean( __( 'Whether the material QR is on.', 'rooster-lms' ), false ) ),
				),
			)
		);
	}

	public function permission( \WP_REST_Request $request ) {
		$logged = $this->logged_in( $request );
		if ( true !== $logged ) {
			return $logged;
		}
		$kind = MaterialQrKind::from_slug( self::str( $request, 'kind' ) );
		return null !== $kind && ( new MaterialQrService() )->can_manage( $kind, self::int( $request, 'id' ), self::user() ) ? true : Errors::forbidden();
	}

	public function read( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$kind = MaterialQrKind::from_slug( self::str( $request, 'kind' ) ) ?? MaterialQrKind::COURSE;
				return self::no_store( MaterialQrCard::data( $kind, self::int( $request, 'id' ), self::user() ) );
			}
		);
	}

	public function write( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$kind = MaterialQrKind::from_slug( self::str( $request, 'kind' ) ) ?? MaterialQrKind::COURSE;
				( new MaterialQrService() )->set( $kind, self::int( $request, 'id' ), (bool) $request->get_param( 'on' ), Actor::admin( self::user() ) );
				return self::no_store( MaterialQrCard::data( $kind, self::int( $request, 'id' ), self::user() ) );
			}
		);
	}
}
