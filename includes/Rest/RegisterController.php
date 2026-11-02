<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Registration\Front\ConfirmPage;
use RoosterLMS\Registration\Front\RegisterError;
use RoosterLMS\Registration\Front\Registrar;
use RoosterLMS\Registration\Front\Submission;

defined( 'ABSPATH' ) || exit;

final class RegisterController extends Controller {

	public function register_routes(): void {
		$text = array(
			'type'     => 'string',
			'required' => false,
		);
		$this->route(
			'/register',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit' ),
					'permission_callback' => array( $this, 'registration_open' ),
					'args'                => array(
						'form_id'               => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'required' => false,
						),
						'email'                 => $text,
						'first_name'            => $text,
						'last_name'             => $text,
						'password'              => $text,
						'phone'                 => $text,
						'organisation'          => $text,
						'job_role'              => $text,
						'registration_type'     => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'required' => false,
						),
						'variant'               => $text,
						'lang'                  => $text,
						'resend'                => array(
							'type'     => 'boolean',
							'required' => false,
						),
						Submission::NONCE_FIELD => $text,
						Submission::HONEYPOT    => $text,
					),
				),
			)
		);
		$this->route(
			'/register/form',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'form' ),
					'permission_callback' => array( $this, 'registration_open' ),
					'args'                => array( 'lang' => $text ),
				),
			)
		);
		$this->route(
			'/register/confirm/(?P<token>[0-9a-f]{64})',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'confirm_page' ),
					'permission_callback' => array( $this, 'token_holder' ),
					'args'                => array(
						'token' => array(
							'type'     => 'string',
							'pattern'  => '^[0-9a-f]{64}$',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'confirm' ),
					'permission_callback' => array( $this, 'token_holder' ),
					'args'                => array(
						'token'    => array(
							'type'     => 'string',
							'pattern'  => '^[0-9a-f]{64}$',
							'required' => true,
						),
						'password' => $text,
						'reset'    => array(
							'type'     => 'boolean',
							'required' => false,
						),
					),
				),
			)
		);
	}

	public function registration_open( \WP_REST_Request $request ): bool|\WP_Error {
		unset( $request );
		if ( ! get_option( 'users_can_register' ) ) {
			return ( new RegisterError( RegisterError::CLOSED ) )->to_wp_error();
		}
		if ( get_current_user_id() > 0 ) {
			return ( new RegisterError( RegisterError::LOGGED_IN ) )->to_wp_error();
		}
		return true;
	}

	public function token_holder( \WP_REST_Request $request ): bool {
		return 1 === preg_match( '/^[0-9a-f]{64}$/', (string) $request->get_param( 'token' ) );
	}

	public function submit( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ) {
				$params = $request->get_params();
				unset( $params['token'] );
				try {
					$result = ! empty( $params['resend'] ) ? Submission::resend( $params ) : Submission::submit( $params );
				} catch ( RegisterError $e ) {
					return $e->to_wp_error();
				}
				return self::no_store( $result );
			}
		);
	}

	public function form( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function (): \WP_REST_Response {
				return self::no_store( array( 'html' => \RoosterLMS\Registration\Front\RegisterBlock::popup() ) + \RoosterLMS\Registration\Front\RegisterBlock::popup_assets() );
			}
		);
	}

	public function confirm_page( \WP_REST_Request $request ): \WP_REST_Response {
		return self::redirect( ConfirmPage::url( (string) $request->get_param( 'token' ) ) );
	}

	public function confirm( \WP_REST_Request $request ): \WP_REST_Response {
		return self::redirect( Registrar::confirm( (string) $request->get_param( 'token' ), (string) $request->get_param( 'password' ), true === rest_sanitize_boolean( $request->get_param( 'reset' ) ) ) );
	}

	private static function redirect( string $url ): \WP_REST_Response {
		$response = new \WP_REST_Response( array( 'redirect' => $url ), 302 );
		$response->header( 'Location', $url );
		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
		return $response;
	}
}
