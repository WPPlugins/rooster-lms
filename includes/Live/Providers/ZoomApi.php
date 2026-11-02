<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Live\Crypto;

defined( 'ABSPATH' ) || exit;

final class ZoomApi {

	public const TOKEN_URL = 'https://zoom.us/oauth/token';

	public const API_URL = 'https://api.zoom.us/v2/';

	public const TOKEN_TRANSIENT = 'rooster_lms_live_zoom_token';

	public const TOKEN_TTL = 3300;

	public const TIMEOUT = 15;

	public function __construct( private readonly ZoomCredentials $credentials ) {}

	public function request( string $method, string $path, ?array $body = null, array $query = array() ): array {
		$url = self::API_URL . ltrim( $path, '/' );
		if ( array() !== $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $query ) ), $url );
		}
		for ( $try = 0; $try < 2; ++$try ) {
			$args = array(
				'method'  => $method,
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->token(),
					'Accept'        => 'application/json',
				),
			);
			if ( null !== $body ) {
				$args['headers']['Content-Type'] = 'application/json';
				$args['body']                    = (string) wp_json_encode( $body );
			}
			$response = wp_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				self::fail( 'network', $response->get_error_message() );
			}
			$status = (int) wp_remote_retrieve_response_code( $response );
			$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$data   = is_array( $data ) ? $data : array();
			if ( 401 === $status && 0 === $try ) {
				self::forget_token();
				continue;
			}
			return array(
				'status' => $status,
				'body'   => $data,
			);
		}
		self::fail( 'http_401', '' );
	}

	public function call( string $method, string $path, ?array $body = null ): array {
		$answer = $this->request( $method, $path, $body );
		if ( $answer['status'] < 200 || $answer['status'] > 299 ) {
			self::fail_answer( $answer );
		}
		return $answer['body'];
	}

	public function token(): string {
		if ( ! $this->credentials->complete() ) {
			self::fail( 'credentials', '' );
		}
		$fp     = $this->credentials->fingerprint();
		$cached = get_transient( self::TOKEN_TRANSIENT );
		if ( is_array( $cached ) && ( $cached['fp'] ?? '' ) === $fp ) {
			$token = Crypto::open( (string) ( $cached['token'] ?? '' ) );
			if ( '' !== $token ) {
				return $token;
			}
		}
		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $this->credentials->client_id . ':' . $this->credentials->client_secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication (RFC 7617), not obfuscation.
					'Accept'        => 'application/json',
				),
				'body'    => array(
					'grant_type' => 'account_credentials',
					'account_id' => $this->credentials->account_id,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			self::fail( 'network', $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data   = is_array( $data ) ? $data : array();
		$token  = is_string( $data['access_token'] ?? null ) ? $data['access_token'] : '';
		if ( 200 !== $status || '' === $token ) {
			self::fail( 'credentials', (string) ( $data['reason'] ?? ( $data['error_description'] ?? ( $data['message'] ?? '' ) ) ) );
		}
		$ttl = isset( $data['expires_in'] ) ? min( self::TOKEN_TTL, max( 60, (int) $data['expires_in'] - 300 ) ) : self::TOKEN_TTL;
		set_transient(
			self::TOKEN_TRANSIENT,
			array(
				'fp'    => $fp,
				'token' => Crypto::seal( $token ),
			),
			$ttl
		);
		return $token;
	}

	public static function forget_token(): void {
		delete_transient( self::TOKEN_TRANSIENT );
	}

	public static function fail_answer( array $answer ): never {
		$code = $answer['body']['code'] ?? null;
		self::fail( is_scalar( $code ) && '' !== (string) $code ? 'zoom_' . (int) $code : 'http_' . $answer['status'], is_string( $answer['body']['message'] ?? null ) ? $answer['body']['message'] : '' );
	}

	public static function fail( string $reason, string $message ): never {
		DomainError::raise(
			ErrorCode::PROVIDER_FAILED,
			array(
				'provider' => 'zoom',
				'reason'   => $reason,
				'message'  => mb_substr( sanitize_text_field( $message ), 0, 200 ),
			)
		);
	}
}
