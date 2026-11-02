<?php

namespace RoosterLMS\Community\Rest;

use RoosterLMS\Community\CommunitySettings;
use RoosterLMS\Domain\Services;
use RoosterLMS\Rest\Args;
use RoosterLMS\Rest\Controller;

defined( 'ABSPATH' ) || exit;

final class WishlistController extends Controller {

	protected function route( string $path, array $endpoints ): void {
		parent::route( $path, Args::strict( $path, $endpoints ) );
	}

	public function register_routes(): void {
		$this->route(
			'/me/wishlist',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'page'     => Args::page(),
						'per_page' => Args::per_page( 50 ),
						'lang'     => Args::lang(),
					),
				),
			)
		);
		$this->route(
			'/me/wishlist/(?P<course_id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'add' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
			)
		);
		$this->route(
			'/community/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'settings' => array(
							'description' => __( 'The settings to change (key => value).', 'rooster-lms' ),
							'type'        => 'object',
							'required'    => true,
						),
						'lang'     => Args::lang(),
					),
				),
			)
		);
	}

	public function can_manage( \WP_REST_Request $request ) {
		unset( $request );
		return $this->can( 'rooster_lms_manage_settings' );
	}

	public function index( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$out = Services::wishlist()->list( self::user(), (int) $request['page'], (int) $request['per_page'] );
				$res = self::paged( array( 'items' => $out['items'] ), $out['total'], (int) $request['per_page'] );
				$res->header( 'Cache-Control', 'no-store, private, max-age=0' );
				return $res;
			}
		);
	}

	public function add( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				Services::wishlist()->add( self::user(), (int) $request['course_id'] );
				return self::no_store( array( 'saved' => true ) );
			}
		);
	}

	public function remove( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				Services::wishlist()->remove( self::user(), (int) $request['course_id'] );
				return self::no_store( array( 'saved' => false ) );
			}
		);
	}

	public function settings( \WP_REST_Request $request ) {
		return $this->run( $request, static fn() => CommunitySettings::all() );
	}

	public function save_settings( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$values = $request['settings'];
				return CommunitySettings::update( is_array( $values ) ? array_intersect_key( $values, CommunitySettings::DEFAULTS ) : array() );
			}
		);
	}
}
