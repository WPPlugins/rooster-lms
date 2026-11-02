<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Account\Signup;

defined( 'ABSPATH' ) || exit;

final class RoosterSignupController extends Controller {

	public function register_routes(): void {
		$this->route(
			'/admin/account/signup-poll',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'poll' ),
					'permission_callback' => array( $this, 'can_poll' ),
					'args'                => array(
						'lang' => Args::lang(),
					),
				),
			)
		);
	}

	public function can_poll( \WP_REST_Request $request ) {
		unset( $request );
		if ( self::user() <= 0 ) {
			return Errors::not_logged_in();
		}
		return current_user_can( 'manage_options' ) ? true : Errors::forbidden();
	}

	public function poll( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );
		return new \WP_REST_Response( Signup::poll(), 200 );
	}
}
