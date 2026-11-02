<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Consent\ConsentService;
use RoosterLMS\Earlier\Unsubscribe;

defined( 'ABSPATH' ) || exit;

final class UnsubscribeController extends Controller {

	public const TOKEN = '\d{1,20}\.[0-9a-f]{32}';

	public function register_routes(): void {
		$args = array(
			'token' => Args::schema(
				array(
					'description' => __( 'The signed token of the e-mail\'s link.', 'rooster-lms' ),
					'type'        => 'string',
					'pattern'     => '^' . self::TOKEN . '$',
					'required'    => true,
				)
			),
			'lang'  => Args::lang(),
		);
		$this->route(
			'/unsubscribe/(?P<token>' . self::TOKEN . ')',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'token_holder' ),
					'args'                => $args,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'stop' ),
					'permission_callback' => array( $this, 'token_holder' ),
					'args'                => $args,
				),
			)
		);
	}

	public function token_holder( \WP_REST_Request $request ) {
		return ConsentService::user_of_token( (string) $request->get_param( 'token' ) ) > 0 ? true : Errors::not_found();
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$answer = Unsubscribe::resolve( (string) $request->get_param( 'token' ), false );
				return self::no_store(
					array(
						'subscribed' => 'confirm' === $answer['state'],
						'message'    => Unsubscribe::title( $answer['state'] ),
					)
				);
			}
		);
	}

	public function stop( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				Unsubscribe::resolve( (string) $request->get_param( 'token' ), true );
				return self::no_store(
					array(
						'subscribed' => false,
						'message'    => __( 'You will not get e-mails about new related lessons any more.', 'rooster-lms' ),
					)
				);
			}
		);
	}
}
