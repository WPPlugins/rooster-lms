<?php

namespace RoosterLMS\Account;

use RoosterLMS\Core\Clock;
use RoosterLMS\Live\Crypto;

defined( 'ABSPATH' ) || exit;

final class RoosterAccount {

	public const OPTION = 'rooster_lms_rooster_account';

	public const WALLET_TRANSIENT = 'rooster_lms_rooster_wallet';

	public const WALLET_TTL = 600;

	public const DEFAULT_HUB = 'https://rooster.systems';

	public const API_BASE = '/wp-json/om-portal/v1/';

	public const STATUS_ROUTE = 'cmi5/status';

	public const TIMEOUT = 15;

	public const KEY_MIN = 8;

	public const KEY_MAX = 200;

	public const CONNECTED = 'connected';

	public const BAD_KEY = 'bad_key';

	public const BAD_HUB = 'bad_hub';

	public const REFUSED = 'refused';

	public const UNREACHABLE = 'unreachable';

	public static function get(): array {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	public static function is_connected(): bool {
		$s = self::get();
		return self::CONNECTED === ( $s['status'] ?? '' ) && '' !== self::key();
	}

	public static function key(): string {
		$sealed = self::get()['key'] ?? '';
		return is_string( $sealed ) ? Crypto::open( $sealed ) : '';
	}

	public static function key_hint(): string {
		$hint = self::get()['hint'] ?? '';
		return is_string( $hint ) && '' !== $hint ? '•••• ' . $hint : '';
	}

	public static function hub_url(): string {
		$hub = self::get()['hub'] ?? '';
		return is_string( $hub ) && '' !== $hub ? $hub : self::DEFAULT_HUB;
	}

	public static function verified_at(): int {
		return (int) ( self::get()['verified_at'] ?? 0 );
	}

	public static function entitlement(): array {
		$e = self::get()['entitlement'] ?? array();
		return is_array( $e ) ? $e : array();
	}

	public static function valid_hub( string $url ): string {
		$url    = untrailingslashit( trim( $url ) );
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$http   = in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		if ( ! is_array( $parts ) || '' === (string) ( $parts['host'] ?? '' ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		if ( 'https' !== $scheme && ! ( $http && 'http' === $scheme ) ) {
			return '';
		}
		return esc_url_raw( $url, array( 'https', 'http' ) );
	}

	public static function valid_key( string $key ): bool {
		$len = strlen( $key );
		return $len >= self::KEY_MIN && $len <= self::KEY_MAX && 1 === preg_match( '/^[\x21-\x7E]+$/', $key );
	}

	public static function connect( string $key, string $hub = '' ): string {
		$key = trim( $key );
		if ( ! self::valid_key( $key ) ) {
			return self::BAD_KEY;
		}
		$hub = self::valid_hub( '' === trim( $hub ) ? self::DEFAULT_HUB : $hub );
		if ( '' === $hub ) {
			return self::BAD_HUB;
		}
		$reply = self::send( $key, $hub, 'GET', self::STATUS_ROUTE, self::status_query() );
		if ( in_array( $reply['code'], array( 401, 403 ), true ) ) {
			self::log( 'refused ' . $reply['code'] );
			return self::REFUSED;
		}
		if ( $reply['code'] < 200 || ( $reply['code'] >= 300 && ! in_array( $reply['code'], array( 400, 429 ), true ) ) ) {
			self::log( 'unreachable ' . $reply['code'] . ' ' . $reply['error'] );
			return self::UNREACHABLE;
		}
		$s = self::get();
		self::put(
			array(
				'key'         => Crypto::seal( $key ),
				'hint'        => substr( $key, -4 ),
				'hub'         => $hub,
				'status'      => self::CONNECTED,
				'verified_at' => Clock::timestamp(),
				'source'      => 'own',
				'fp'          => self::fp(),
				'fp_home'     => home_url(),
				'entitlement' => is_array( $s['entitlement'] ?? null ) ? $s['entitlement'] : array(),
			)
		);
		delete_transient( self::WALLET_TRANSIENT );
		if ( 200 === $reply['code'] ) {
			self::remember_status( $reply['json'] );
		}
		do_action( 'rooster_lms_account_connected', $hub );
		return self::CONNECTED;
	}

	public static function adopt( string $key, string $hub ): bool {
		$key = trim( $key );
		$hub = self::valid_hub( '' === trim( $hub ) ? self::DEFAULT_HUB : $hub );
		if ( self::is_connected() || ! self::valid_key( $key ) || '' === $hub ) {
			return false;
		}
		self::put(
			array(
				'key'         => Crypto::seal( $key ),
				'hint'        => substr( $key, -4 ),
				'hub'         => $hub,
				'status'      => self::CONNECTED,
				'verified_at' => 0,
				'source'      => 'adopted',
				'fp'          => self::fp(),
				'fp_home'     => home_url(),
				'entitlement' => array(),
			)
		);
		delete_transient( self::WALLET_TRANSIENT );
		return true;
	}

	public static function disconnect(): void {
		delete_option( self::OPTION );
		delete_transient( self::WALLET_TRANSIENT );
		do_action( 'rooster_lms_account_disconnected', 'admin' );
	}

	public static function request( string $method, string $route, array $query = array(), ?array $body = null, int $timeout = self::TIMEOUT ): array {
		if ( ! self::is_connected() ) {
			return self::reply( 0, array(), 'not_connected' );
		}
		return self::send( self::key(), self::hub_url(), $method, $route, $query, $body, $timeout );
	}

	public static function wallet(): ?RoosterWallet {
		$cached = self::cached_wallet();
		if ( ! self::is_connected() ) {
			return null;
		}
		if ( null !== $cached && Clock::timestamp() - $cached->fetched_at < self::WALLET_TTL ) {
			return $cached;
		}
		return self::refresh_wallet() ?? $cached;
	}

	public static function cached_wallet(): ?RoosterWallet {
		if ( ! self::is_connected() ) {
			return null;
		}
		return RoosterWallet::from_array( get_transient( self::WALLET_TRANSIENT ) );
	}

	public static function refresh_wallet(): ?RoosterWallet {
		if ( ! self::is_connected() ) {
			return null;
		}
		$reply = self::request( 'GET', self::STATUS_ROUTE, self::status_query() );
		if ( 200 !== $reply['code'] ) {
			self::log( 'wallet ' . $reply['code'] . ' ' . $reply['error'] );
			return null;
		}
		return self::remember_status( $reply['json'] );
	}

	public static function remember_wallet( ?int $balance_micros, string $topup_url = '' ): ?RoosterWallet {
		if ( ! self::is_connected() ) {
			return null;
		}
		$wallet = new RoosterWallet( $balance_micros, self::safe_url( $topup_url ), Clock::timestamp() );
		set_transient( self::WALLET_TRANSIENT, $wallet->to_array() );
		return $wallet;
	}

	public const TIERS = array( 'free', 'pro', 'enterprise' );

	public static function remember_entitlement( $block ): void {
		if ( ! self::is_connected() || ! is_array( $block ) || ! in_array( $block['tier'] ?? null, self::TIERS, true ) ) {
			return;
		}
		$entitlement = array(
			'tier'       => (string) $block['tier'],
			'expires_at' => is_string( $block['expires_at'] ?? null ) ? (string) $block['expires_at'] : '',
			'trial'      => ! empty( $block['trial'] ),
			'status'     => is_string( $block['status'] ?? null ) ? (string) $block['status'] : '',
			'at'         => Clock::timestamp(),
		);
		$band        = self::band( $block['band'] ?? null );
		if ( null !== $band ) {
			$entitlement['band'] = $band;
		}
		$s     = self::get();
		$known = is_array( $s['entitlement'] ?? null ) ? $s['entitlement'] : array();
		unset( $known['at'] );
		$compare = $entitlement;
		unset( $compare['at'] );
		if ( $known === $compare ) {
			return;
		}
		$s['entitlement'] = $entitlement;
		self::put( $s );
	}

	public static function trial_days_left(): ?int {
		$e = self::entitlement();
		if ( empty( $e['trial'] ) || 'pro' !== ( $e['tier'] ?? '' ) || '' === (string) ( $e['expires_at'] ?? '' ) ) {
			return null;
		}
		$end = strtotime( (string) $e['expires_at'] );
		return false === $end ? null : max( 0, (int) ceil( ( $end - Clock::timestamp() ) / DAY_IN_SECONDS ) );
	}

	public static function fp(): string {
		$stored = self::get()['fp'] ?? '';
		return is_string( $stored ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $stored ) ? $stored : substr( hash( 'sha256', home_url() . '|' . wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function site_host(): string {
		$host = (string) preg_replace( '/[^a-z0-9.\-]/', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		return substr( str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host, 0, 191 );
	}

	public static function status_query(): array {
		$query = array(
			'fp'       => self::fp(),
			'site_url' => home_url(),
			'src'      => 'host=' . self::site_host() . ';',
		);
		if ( self::is_connected() ) {
			$query['learners'] = (string) \RoosterLMS\Orgs\OrgSizes::largest_learner_count();
		}
		return $query;
	}

	private static function band( $band ): ?array {
		if ( ! is_array( $band ) || ! isset( $band['limit'] ) || ! is_numeric( $band['limit'] ) ) {
			return null;
		}
		return array(
			'limit'      => max( 0, (int) $band['limit'] ),
			'reported'   => isset( $band['reported'] ) && is_numeric( $band['reported'] ) ? max( 0, (int) $band['reported'] ) : 0,
			'over_since' => is_string( $band['over_since'] ?? null ) ? sanitize_text_field( (string) $band['over_since'] ) : '',
		);
	}

	private static function remember_status( array $j ): ?RoosterWallet {
		$credits = is_array( $j['credits'] ?? null ) ? $j['credits'] : array();
		$micros  = isset( $credits['remaining_usd_micros'] ) && is_numeric( $credits['remaining_usd_micros'] ) ? (int) $credits['remaining_usd_micros'] : null;
		$topup   = is_string( $credits['topup_url'] ?? null ) ? (string) $credits['topup_url'] : '';
		$ent     = is_array( $j['entitlement'] ?? null ) ? $j['entitlement'] : array();
		if ( isset( $ent['tier'] ) ) {
			self::remember_entitlement(
				array(
					'tier'       => $ent['tier'],
					'expires_at' => $ent['expires_at'] ?? '',
					'trial'      => ! empty( $ent['trial'] ),
					'status'     => is_array( $ent['site'] ?? null ) ? ( $ent['site']['status'] ?? '' ) : '',
					'band'       => $ent['band'] ?? null,
				)
			);
		}
		return self::remember_wallet( $micros, $topup );
	}

	private static function safe_url( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$ok   = 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) && in_array( $host, array( 'rooster.systems', strtolower( (string) wp_parse_url( self::hub_url(), PHP_URL_HOST ) ) ), true );
		return $ok ? esc_url_raw( $url ) : '';
	}

	private static function send( string $key, string $hub, string $method, string $route, array $query = array(), ?array $body = null, int $timeout = self::TIMEOUT ): array {
		$url   = $hub . self::API_BASE . ltrim( $route, '/' );
		$pairs = array();
		foreach ( $query as $k => $v ) {
			$pairs[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		if ( array() !== $pairs ) {
			$url .= '?' . implode( '&', $pairs );
		}
		$headers = array(
			'X-OM-API-Key' => $key,
			'Accept'       => 'application/json',
		);
		$args    = array(
			'method'      => strtoupper( $method ),
			'headers'     => $headers,
			'timeout'     => $timeout,
			'redirection' => 0,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return self::reply( 0, array(), 'transport' );
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return self::reply( (int) wp_remote_retrieve_response_code( $response ), is_array( $json ) ? $json : array(), '' );
	}

	private static function reply( int $code, array $json, string $error ): array {
		return array(
			'code'  => $code,
			'json'  => $json,
			'error' => $error,
		);
	}

	private static function put( array $s ): void {
		update_option( self::OPTION, $s, true );
	}

	public static function log( string $what ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( 'rooster-lms: account ' . $what ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log line, codes only (P10).
		}
	}
}
