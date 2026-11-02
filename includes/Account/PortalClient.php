<?php

namespace RoosterLMS\Account;

defined( 'ABSPATH' ) || exit;

final class PortalClient {

	public const ROUTE = 'rooster-lms-install';

	public const SECRET_OPTION = 'rooster_lms_portal_secret';

	public const OUTBOX_OPTION = 'rooster_lms_portal_outbox';

	public const ENROL_ERROR_OPTION = 'rooster_lms_portal_enrol_error';

	public const CHALLENGE_TRANSIENT = 'rooster_lms_portal_challenge';

	public const ENROL_BLOCK_TRANSIENT = 'rooster_lms_portal_enrol_block';

	public const FLUSH_HOOK = 'rooster_lms_portal_outbox_flush';

	public const GROUP = 'rooster-lms';

	public const QUEUE_MAX = 20;

	public const QUEUE_TTL = 7 * DAY_IN_SECONDS;

	public const RETRY_DELAY = 15 * MINUTE_IN_SECONDS;

	private static bool $registered = false;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_action( self::FLUSH_HOOK, array( self::class, 'flush' ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			'rooster-lms/v1',
			'/install-echo',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( self::class, 'echo_permission' ),
				'callback'            => array( self::class, 'rest_echo' ),
				'args'                => array(
					'c' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);
	}

	public static function echo_permission(): bool {
		return true;
	}

	public static function rest_echo( \WP_REST_Request $request ): \WP_REST_Response {
		$given  = (string) $request->get_param( 'c' );
		$stored = get_transient( self::CHALLENGE_TRANSIENT );
		$stored = is_string( $stored ) ? $stored : '';
		if ( '' === $given || '' === $stored || ! hash_equals( $stored, $given ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 404 );
		}
		return new \WP_REST_Response(
			array(
				'ok'        => true,
				'fp'        => RoosterAccount::fp(),
				'challenge' => $stored,
				'home'      => home_url(),
			),
			200
		);
	}

	public static function endpoint( string $path ): string {
		return RoosterAccount::hub_url() . RoosterAccount::API_BASE . self::ROUTE . '/' . ltrim( $path, '/' );
	}

	public static function secret(): string {
		$stored = get_option( self::SECRET_OPTION, array() );
		return is_array( $stored ) && is_string( $stored['secret'] ?? null ) ? $stored['secret'] : '';
	}

	private static function store_secret( string $secret ): void {
		update_option(
			self::SECRET_OPTION,
			array(
				'secret' => $secret,
				'prev'   => self::secret(),
			),
			false
		);
	}

	public static function enrol_error(): array {
		$error = get_option( self::ENROL_ERROR_OPTION, array() );
		return is_array( $error ) && ! empty( $error['code'] ) ? $error : array();
	}

	private static function args( string $body, int $timeout, array $headers = array() ): array {
		return array(
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			) + $headers,
			'body'    => $body,
			'timeout' => $timeout,
		);
	}

	private static function body( $response ): array {
		if ( is_wp_error( $response ) ) {
			return array();
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $decoded ) ? $decoded : array();
	}

	public static function ensure_enrolled(): string {
		$have = self::secret();
		if ( '' !== $have || get_transient( self::ENROL_BLOCK_TRANSIENT ) ) {
			return $have;
		}
		$fp       = RoosterAccount::fp();
		$response = wp_remote_post(
			self::endpoint( 'enrol' ),
			self::args(
				(string) wp_json_encode(
					array(
						'fp'             => $fp,
						'site_url'       => home_url(),
						'plugin_version' => ROOSTER_LMS_VERSION,
					)
				),
				15
			)
		);
		$body     = self::body( $response );
		if ( 404 === (int) wp_remote_retrieve_response_code( $response ) ) {
			set_transient( self::ENROL_BLOCK_TRANSIENT, 1, DAY_IN_SECONDS );
			self::remember_enrol_error( 'portal_not_ready', '' );
			return '';
		}
		if ( empty( $body['challenge'] ) || ! is_string( $body['challenge'] ) ) {
			return '';
		}
		set_transient( self::CHALLENGE_TRANSIENT, $body['challenge'], 10 * MINUTE_IN_SECONDS );
		$done = self::body(
			wp_remote_post(
				self::endpoint( 'enrol/complete' ),
				self::args(
					(string) wp_json_encode(
						array(
							'fp'       => $fp,
							'site_url' => home_url(),
						)
					),
					20
				)
			)
		);
		delete_transient( self::CHALLENGE_TRANSIENT );
		if ( ! empty( $done['install_secret'] ) && is_string( $done['install_secret'] ) ) {
			self::store_secret( $done['install_secret'] );
			delete_option( self::ENROL_ERROR_OPTION );
			return $done['install_secret'];
		}
		if ( ! empty( $done['terminal'] ) ) {
			set_transient( self::ENROL_BLOCK_TRANSIENT, 1, DAY_IN_SECONDS );
			self::remember_enrol_error( (string) ( $done['error_code'] ?? 'enrol_refused' ), (string) ( $done['detail'] ?? '' ) );
		}
		return '';
	}

	private static function remember_enrol_error( string $code, string $detail ): void {
		update_option(
			self::ENROL_ERROR_OPTION,
			array(
				'code'   => sanitize_key( $code ),
				'detail' => sanitize_key( $detail ),
				'at'     => time(),
			),
			false
		);
	}

	public static function send( string $path, array $payload ): array {
		$payload['fp']       = RoosterAccount::fp();
		$payload['site_url'] = home_url();
		$json    = (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$headers = array();
		$secret  = self::ensure_enrolled();
		if ( '' !== $secret ) {
			$ts      = (string) time();
			$headers = array(
				'X-OM-Install'     => $payload['fp'],
				'X-OM-Install-Ts'  => $ts,
				'X-OM-Install-Sig' => hash_hmac( 'sha256', $json . ':' . $ts, $secret ),
			);
		}
		$response = wp_remote_post( self::endpoint( $path ), self::args( $json, 15, $headers ) );
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$body     = self::body( $response );
		if ( ! empty( $body['rotate'] ) && is_string( $body['rotate'] ) ) {
			self::store_secret( $body['rotate'] );
		}
		if ( ! empty( $body['resync'] ) ) {
			delete_option( self::SECRET_OPTION );
		}
		return array(
			'ok'       => $code >= 200 && $code < 300,
			'terminal' => ! empty( $body['terminal'] ),
			'code'     => $code,
		);
	}

	public static function submit( string $path, array $payload ): array {
		$result = self::send( $path, $payload );
		$queued = ! $result['ok'] && ! $result['terminal'];
		if ( $queued ) {
			self::queue( $path, $payload );
		}
		return $result + array( 'queued' => $queued );
	}

	public static function outbox(): array {
		$items = get_option( self::OUTBOX_OPTION, array() );
		$out   = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( is_array( $item ) && is_string( $item['path'] ?? null ) && is_array( $item['payload'] ?? null ) ) {
				$out[] = array(
					'path'      => $item['path'],
					'payload'   => $item['payload'],
					'queued_at' => (int) ( $item['queued_at'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	private static function queue( string $path, array $payload ): void {
		$items   = self::outbox();
		$items[] = array(
			'path'      => $path,
			'payload'   => $payload,
			'queued_at' => time(),
		);
		update_option( self::OUTBOX_OPTION, array_slice( $items, -self::QUEUE_MAX ), false );
		self::schedule();
	}

	private static function schedule(): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::FLUSH_HOOK,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		if ( array() === $pending ) {
			as_schedule_single_action( time() + self::RETRY_DELAY, self::FLUSH_HOOK, array(), self::GROUP );
		}
	}

	public static function flush(): void {
		$items = self::outbox();
		if ( array() === $items ) {
			return;
		}
		$keep = array();
		foreach ( $items as $item ) {
			if ( time() - $item['queued_at'] > self::QUEUE_TTL ) {
				continue;
			}
			$result = self::send( $item['path'], $item['payload'] );
			if ( ! $result['ok'] && ! $result['terminal'] ) {
				$keep[] = $item;
			}
		}
		if ( array() === $keep ) {
			delete_option( self::OUTBOX_OPTION );
			return;
		}
		update_option( self::OUTBOX_OPTION, $keep, false );
		self::schedule();
	}
}
