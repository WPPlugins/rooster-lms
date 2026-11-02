<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Consent\ConsentSource;
use RoosterLMS\Consent\OffersConsent;
use RoosterLMS\Consent\ServiceNotice;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class AccountNotificationsController extends Controller {

	public const SERVICE_FIELDS = array(
		'reminders'  => ServiceNotice::REMINDERS,
		'changes'    => ServiceNotice::CHANGES,
		'recordings' => ServiceNotice::RECORDINGS,
	);

	public function register_routes(): void {
		$switch = static fn( string $description ): array => Args::schema(
			array(
				'description' => $description,
				'type'        => 'boolean',
			)
		);
		$this->route(
			'/account/notifications',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array( 'lang' => Args::lang() ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'logged_in' ),
					'args'                => array(
						'offers'     => $switch( __( 'E-mail me about new lessons related to mine.', 'rooster-lms' ) ),
						'reminders'  => $switch( __( 'Reminders before live lessons.', 'rooster-lms' ) ),
						'changes'    => $switch( __( 'Changes and cancellations of live lessons.', 'rooster-lms' ) ),
						'recordings' => $switch( __( 'New recordings of my lessons.', 'rooster-lms' ) ),
						'lang'       => Args::lang(),
					),
				),
			)
		);
	}

	public function show( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function (): \WP_REST_Response {
				return self::no_store( self::state( self::user() ) );
			}
		);
	}

	public function save( \WP_REST_Request $request ) {
		return $this->run(
			$request,
			static function () use ( $request ): \WP_REST_Response {
				$user    = self::user();
				$actor   = Actor::learner( $user );
				$consent = Services::consent();
				if ( $request->has_param( 'offers' ) && null !== $request->get_param( 'offers' ) ) {
					$consent->set_offers( $user, (bool) $request->get_param( 'offers' ), ConsentSource::SETTINGS, $actor );
				}
				foreach ( self::SERVICE_FIELDS as $field => $notice ) {
					if ( $request->has_param( $field ) && null !== $request->get_param( $field ) ) {
						$consent->set_service( $user, $notice, (bool) $request->get_param( $field ), $actor );
					}
				}
				return self::no_store( self::state( $user ) + array( 'message' => __( 'Your notification settings are saved.', 'rooster-lms' ) ) );
			}
		);
	}

	public static function state( int $user_id ): array {
		$of  = Services::consent()->of( $user_id );
		$out = array(
			'offers'       => OffersConsent::YES === $of['offers'],
			'offers_state' => $of['offers']->slug(),
			'offers_at'    => $of['at'],
		);
		foreach ( self::SERVICE_FIELDS as $field => $notice ) {
			$out[ $field ] = 0 === ( $of['service_off'] & $notice->value );
		}
		return $out;
	}
}
