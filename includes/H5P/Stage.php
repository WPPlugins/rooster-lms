<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;

defined( 'ABSPATH' ) || exit;

final class Stage {

	public const ACTION = 'rooster_lms_h5p_stage';

	public const MIN = 80;
	public const MAX = 4000;

	public const AGREE = 24;

	public const RATE = 60;

	public const KEEP = 8;

	public const MAX_CONTENTS = 20;

	public const PART = '/^(?:[1-9][0-9]{0,19}|q-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/';

	public const KEEP_DAYS = 30;

	private static ?array $learned = null;

	public const ROUTE = '/h5p/stage';

	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
	}

	public static function route(): void {
		register_rest_route(
			'rooster-lms/v1',
			self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'record' ),
				'permission_callback' => array( self::class, 'permit' ),
				'args'                => array(
					'nonce'  => array(
						'description' => __( 'The page\'s stage nonce.', 'rooster-lms' ),
						'type'        => 'string',
						'required'    => true,
						'maxLength'   => 64,
					),
					'device' => array(
						'description' => __( 'The device class the page was served for.', 'rooster-lms' ),
						'type'        => 'string',
						'required'    => true,
						'enum'        => array( 'mobile', 'desktop', 'all' ),
					),
					'path'   => array(
						'description' => __( 'The page\'s path and query.', 'rooster-lms' ),
						'type'        => 'string',
						'required'    => true,
						'maxLength'   => 300,
						'pattern'     => '^/(?!/)',
					),
					'h'      => array(
						'description' => __( 'The settled heights: a JSON object, part (a content\'s id or a question widget\'s) => px.', 'rooster-lms' ),
						'type'        => 'string',
						'required'    => true,
						'maxLength'   => 2000,
					),
				),
			)
		);
	}

	public static function device(): string {
		$class = '\\Rooster\\Core\\DeviceClass';
		if ( class_exists( $class ) && is_callable( array( $class, 'enabled' ) ) && is_callable( array( $class, 'current' ) ) && $class::enabled() ) {
			$device = (string) $class::current();
			return in_array( $device, array( 'mobile', 'desktop' ), true ) ? $device : 'all';
		}
		return 'all';
	}

	public static function variant( ?string $path = null ): string {
		return function_exists( 'rooster_render_variant' ) ? (string) rooster_render_variant( $path ) : '';
	}

	public static function path( string $url ): string {
		$parts = wp_parse_url( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ? 'http://x' . $url : $url );
		$parts = is_array( $parts ) ? $parts : array();
		$path  = (string) ( $parts['path'] ?? '' );
		parse_str( (string) ( $parts['query'] ?? '' ), $args );
		foreach ( array_keys( (array) $args ) as $key ) {
			if ( str_starts_with( (string) $key, 'utm_' ) || in_array( $key, array( 'fbclid', 'gclid', 'msclkid', 'srsltid', 'ttclid', 'rooster_layer', 'rooster_css', 'rooster_v' ), true ) ) {
				unset( $args[ $key ] );
			}
		}
		ksort( $args );
		return ( '' !== $path ? $path : '/' ) . ( array() !== $args ? '?' . http_build_query( $args ) : '' );
	}

	public static function key( string $path, string $device, string $variant = '' ): string {
		return md5( $path . '|' . $device . ( '' !== $variant ? '|' . $variant : '' ) );
	}

	public static function learned( int|string $part ): ?int {
		if ( null === self::$learned ) {
			self::$learned = array();
			$uri           = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
			$path          = self::path( '/' . ltrim( $uri, '/' ) );
			$key           = self::key( $path, self::device(), self::variant( (string) wp_parse_url( 'http://x' . $path, PHP_URL_PATH ) ) );
			try {
				foreach ( Db::rows( 'SELECT part, height FROM %i WHERE page_key = %s', Db::table( 'h5p_stages' ), $key ) as $row ) {
					self::$learned[ (string) $row['part'] ] = (int) $row['height'];
				}
			} catch ( \RoosterLMS\Data\DbError $e ) {
				unset( $e );
			}
		}
		return self::$learned[ (string) $part ] ?? null;
	}

	public static function attributes( int|string $part ): string {
		$height = self::learned( $part );
		return null === $height ? '' : ' data-rl-stage="' . (int) $height . '" style="min-height:' . (int) $height . 'px"';
	}

	public static function config(): array {
		$type = get_post_type_object( \RoosterLMS\Content\PostTypes::LESSON );
		if ( null !== $type && current_user_can( (string) $type->cap->edit_posts ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- the lesson type's own capability.
			return array();
		}
		return array(
			'url'    => rest_url( \RoosterLMS\Rest\Controller::NAMESPACE . self::ROUTE ),
			'nonce'  => wp_create_nonce( self::ACTION ),
			'rest'   => wp_create_nonce( 'wp_rest' ),
			'device' => self::device(),
		);
	}

	private static function address(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 20 );
	}

	public static function permit( \WP_REST_Request $request ) {
		if ( ! wp_verify_nonce( (string) $request->get_param( 'nonce' ), self::ACTION ) ) {
			return new \WP_Error( 'rooster_lms_stage_nonce', __( 'The page has expired.', 'rooster-lms' ), array( 'status' => 403 ) );
		}
		if ( array() === self::config() ) {
			return new \WP_Error( 'rooster_lms_stage_staff', __( 'Staff do not report.', 'rooster-lms' ), array( 'status' => 403 ) );
		}
		$rate = 'rooster_lms_stage_rate_' . self::address();
		$sent = (int) get_transient( $rate );
		if ( $sent >= self::RATE ) {
			return new \WP_Error( 'rooster_lms_stage_rate', __( 'Too many reports.', 'rooster-lms' ), array( 'status' => 429 ) );
		}
		set_transient( $rate, $sent + 1, HOUR_IN_SECONDS );
		return true;
	}

	public static function record( \WP_REST_Request $request ) {
		$sizes = json_decode( (string) $request->get_param( 'h' ), true );
		if ( ! is_array( $sizes ) || count( $sizes ) > self::MAX_CONTENTS ) {
			return new \WP_Error( 'rooster_lms_stage_heights', __( 'The heights are not a short list.', 'rooster-lms' ), array( 'status' => 400 ) );
		}
		$path = self::path( (string) $request->get_param( 'path' ) );
		$set  = self::store( self::key( $path, (string) $request->get_param( 'device' ), self::variant( (string) wp_parse_url( 'http://x' . $path, PHP_URL_PATH ) ) ), $sizes, self::address() );
		return new \WP_REST_Response( array( 'set' => count( $set ) ) );
	}

	public static function store( string $key, array $sizes, string $addr ): array {
		$reports = Db::table( 'h5p_stage_reports' );
		$stages  = Db::table( 'h5p_stages' );
		$now     = Clock::now();
		$week    = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - WEEK_IN_SECONDS );
		$set     = array();
		foreach ( $sizes as $id => $h ) {
			$id = (string) $id;
			if ( 1 !== preg_match( self::PART, $id ) || ! is_numeric( $h ) ) {
				continue;
			}
			$h = (int) round( (float) $h );
			if ( $h < self::MIN || $h > self::MAX ) {
				continue;
			}
			Db::query( 'INSERT INTO %i (page_key, part, addr, height, reported_at) VALUES (%s, %s, %s, %d, %s) ON DUPLICATE KEY UPDATE height = VALUES(height), reported_at = VALUES(reported_at)', $reports, $key, $id, $addr, $h, $now );
			$recent = array_map( 'intval', Db::col( 'SELECT height FROM %i WHERE page_key = %s AND part = %s AND reported_at >= %s ORDER BY reported_at DESC, addr LIMIT %d', $reports, $key, $id, $week, self::KEEP ) );
			$agree = array_values( array_filter( $recent, static fn( int $r ): bool => abs( $r - $h ) <= self::AGREE ) );
			if ( count( $agree ) < 2 ) {
				continue;
			}
			sort( $agree );
			$height = $agree[ intdiv( count( $agree ), 2 ) ];
			Db::query( 'INSERT INTO %i (page_key, part, height, updated_at) VALUES (%s, %s, %d, %s) ON DUPLICATE KEY UPDATE height = VALUES(height), updated_at = VALUES(updated_at)', $stages, $key, $id, $height, $now );
			$set[ $id ] = $height;
		}
		self::$learned = null;
		return $set;
	}

	public static function prune(): int {
		$week = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - WEEK_IN_SECONDS );
		$old  = gmdate( 'Y-m-d H:i:s', Clock::timestamp() - self::KEEP_DAYS * DAY_IN_SECONDS );
		return Db::query( 'DELETE FROM %i WHERE reported_at < %s', Db::table( 'h5p_stage_reports' ), $week ) + Db::query( 'DELETE FROM %i WHERE updated_at < %s', Db::table( 'h5p_stages' ), $old );
	}

	public static function reset(): void {
		self::$learned = null;
	}
}
