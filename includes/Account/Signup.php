<?php

namespace RoosterLMS\Account;

use RoosterLMS\Core\Clock;

defined( 'ABSPATH' ) || exit;

final class Signup {

	public const OPTION = 'rooster_lms_rooster_signup';

	public const THROTTLE = 'rooster_lms_rooster_signup_poll';

	public const TIMEOUT = 15;

	public const LOAD_EVERY = 15;

	public const STARTED = 'started';

	public const INVALID_EMAIL = 'invalid_email';

	public const MISSING_FIELDS = 'missing_fields';

	public const RATE_LIMITED = 'rate_limited';

	public const CLOSED = 'closed';

	public const CLOSED_CODE = 'signup_closed';

	public const UNREACHABLE = 'unreachable';

	public const FAILED = 'failed';

	private const STOP = array( 'rejected', 'expired', 'installed', 'not_found', 'missing_claim', 'fingerprint_mismatch' );

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'poll_on_load' ) );
	}

	public static function door(): string {
		$door = apply_filters( 'rooster_lms_signup_door', 'rooster-lms-install' );
		return is_string( $door ) && 1 === preg_match( '/^[a-z0-9-]{1,40}$/', $door ) ? $door : 'rooster-lms-install';
	}

	public static function body( string $email, string $first, string $surname, string $company, string $fp ): array {
		return array(
			'email'          => $email,
			'first_name'     => $first,
			'surname'        => $surname,
			'company'        => $company,
			'fp'             => $fp,
			'plugin_version' => defined( 'ROOSTER_LMS_VERSION' ) ? (string) constant( 'ROOSTER_LMS_VERSION' ) : '',
			'site_url'       => home_url(),
			'src'            => 'host=' . RoosterAccount::site_host() . ';',
			'partner_code'   => '',
		);
	}

	public static function pending(): array {
		$claim = get_option( self::OPTION, array() );
		return is_array( $claim ) && '' !== (string) ( $claim['claim'] ?? '' ) ? $claim : array();
	}

	public static function start( string $email, string $first, string $surname, string $company ): string {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return self::INVALID_EMAIL;
		}
		if ( '' === trim( $first ) || '' === trim( $surname ) || '' === trim( $company ) ) {
			return self::MISSING_FIELDS;
		}
		$fp    = RoosterAccount::fp();
		$reply = self::post( 'signup', self::body( $email, trim( $first ), trim( $surname ), trim( $company ), $fp ) );
		$error = (string) ( $reply['json']['error_code'] ?? '' );
		if ( 0 === $reply['code'] ) {
			RoosterAccount::log( 'signup transport' );
			return self::UNREACHABLE;
		}
		if ( 429 === $reply['code'] ) {
			return self::RATE_LIMITED;
		}
		if ( 503 === $reply['code'] && self::CLOSED_CODE === $error ) {
			return self::CLOSED;
		}
		if ( 400 === $reply['code'] && in_array( $error, array( self::INVALID_EMAIL, self::MISSING_FIELDS ), true ) ) {
			return $error;
		}
		$claim = is_string( $reply['json']['claim'] ?? null ) ? (string) $reply['json']['claim'] : '';
		if ( $reply['code'] < 200 || $reply['code'] >= 300 || '' === $claim ) {
			RoosterAccount::log( 'signup ' . $reply['code'] );
			return self::FAILED;
		}
		update_option(
			self::OPTION,
			array(
				'claim'      => $claim,
				'fp'         => $fp,
				'email'      => $email,
				'expires_at' => is_string( $reply['json']['expires_at'] ?? null ) ? (string) $reply['json']['expires_at'] : '',
				'started_at' => Clock::timestamp(),
				'trial_days' => max( 0, (int) ( $reply['json']['trial_days'] ?? 0 ) ),
			),
			true
		);
		delete_transient( self::THROTTLE );
		return self::STARTED;
	}

	public static function poll(): array {
		$claim = self::pending();
		if ( array() === $claim ) {
			return array( 'status' => 'none' );
		}
		$fp     = is_string( $claim['fp'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $claim['fp'] ) ? $claim['fp'] : RoosterAccount::fp();
		$reply  = self::post(
			'signup/poll',
			array(
				'claim' => (string) $claim['claim'],
				'fp'    => $fp,
			)
		);
		$j      = $reply['json'];
		$status = (string) ( $j['status'] ?? ( $j['error_code'] ?? '' ) );
		if ( 0 === $reply['code'] || $reply['code'] >= 500 ) {
			return array( 'status' => 'pending' );
		}
		if ( 409 === $reply['code'] || 'fingerprint_mismatch' === $status ) {
			self::cancel();
			return array( 'status' => 'mismatch' );
		}
		if ( 'rejected' === $status ) {
			self::cancel();
			return array( 'status' => 'rejected' );
		}
		if ( in_array( $reply['code'], array( 400, 404 ), true ) || in_array( $status, self::STOP, true ) ) {
			self::cancel();
			return array( 'status' => 'expired' );
		}
		if ( 'pending_approval' === $status ) {
			$partner = sanitize_text_field( (string) ( $j['partner_name'] ?? '' ) );
			if ( ( $claim['approval']['partner'] ?? null ) !== $partner ) {
				$claim['approval'] = array(
					'partner' => $partner,
					'since'   => Clock::timestamp(),
				);
				update_option( self::OPTION, $claim, true );
			}
			return array(
				'status'  => 'pending_approval',
				'partner' => $partner,
			);
		}
		$key = is_string( $j['api_key'] ?? null ) ? trim( (string) $j['api_key'] ) : '';
		if ( 'ready' === $status && '' !== $key ) {
			if ( RoosterAccount::CONNECTED !== RoosterAccount::connect( $key, RoosterAccount::DEFAULT_HUB ) ) {
				return array( 'status' => 'pair_failed' );
			}
			self::cancel();
			return array(
				'status'     => 'connected',
				'trial_days' => (int) ( $claim['trial_days'] ?? 0 ),
			);
		}
		return array( 'status' => 'pending' );
	}

	public static function poll_on_load(): void {
		if ( wp_doing_ajax() || array() === self::pending() || ! current_user_can( 'manage_options' ) || false !== get_transient( self::THROTTLE ) ) {
			return;
		}
		set_transient( self::THROTTLE, 1, self::LOAD_EVERY );
		self::poll();
	}

	public static function cancel(): void {
		delete_option( self::OPTION );
		delete_transient( self::THROTTLE );
	}

	private static function post( string $path, array $body ): array {
		$response = wp_remote_post(
			RoosterAccount::DEFAULT_HUB . RoosterAccount::API_BASE . self::door() . '/' . $path,
			array(
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => (string) wp_json_encode( $body ),
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'code' => 0,
				'json' => array(),
			);
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'json' => is_array( $json ) ? $json : array(),
		);
	}
}
