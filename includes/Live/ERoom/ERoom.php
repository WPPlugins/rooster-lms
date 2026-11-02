<?php

namespace RoosterLMS\Live\ERoom;

use RoosterLMS\Admin\Request;

defined( 'ABSPATH' ) || exit;

final class ERoom {

	public const MEETING = 'stm-zoom';

	public const WEBINAR = 'stm-zoom-webinar';

	public const MS_MEETING = 'ms-zoom';

	public const SETTINGS_OPTION = 'stm_zoom_settings';

	public const META_SERVICE = 'stm_select_gm_zoom';

	public const META_ZOOM_DATA = 'stm_zoom_data';

	public const WPORG_URL = 'https://wordpress.org/plugins/eroom-zoom-meetings-webinar/';

	public const SERVICES = array( 'zoom', 'gm', 'mst' );

	public const EROOM_WRITES = array( 'stm_password' );

	private static ?array $saving = null;

	private static ?object $handler = null;

	public static function active(): bool {
		return (bool) apply_filters( 'rooster_lms_live_eroom_active', defined( 'STM_ZOOM_VERSION' ) );
	}

	public static function pro(): bool {
		return self::active() && (bool) apply_filters( 'rooster_lms_live_eroom_pro', defined( 'STM_ZOOM_PRO_PATH' ) );
	}

	public static function is_type( string $post_type ): bool {
		return self::MEETING === $post_type || self::WEBINAR === $post_type;
	}

	public static function services(): array {
		return self::pro() ? self::SERVICES : array( 'zoom' );
	}

	public static function date_ms( string $local_date ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $local_date, 0, 10 ), new \DateTimeZone( 'UTC' ) );
		return false === $date ? '' : (string) ( $date->getTimestamp() * 1000 );
	}

	public static function flag( bool $on ): string {
		return $on ? 'on' : '';
	}

	public static function save_meeting( array $postarr, array $meta ) {
		if ( ! self::is_type( (string) ( $postarr['post_type'] ?? '' ) ) ) {
			return new \WP_Error( 'rooster_lms_not_eroom', 'Not an eRoom meeting.' );
		}
		if ( 'UTC' !== date_default_timezone_get() ) {
			return new \WP_Error( 'rooster_lms_eroom_zone', 'PHP\'s default time zone is not UTC in this request: eRoom would compute a shifted start.' );
		}
		$meta                  = array_filter( $meta, static fn( string $key ): bool => str_starts_with( $key, 'stm_' ), ARRAY_FILTER_USE_KEY );
		$postarr['meta_input'] = $meta;

		$injected     = array_merge(
			array(
				'post_type'   => (string) $postarr['post_type'],
				'post_title'  => (string) ( $postarr['post_title'] ?? '' ),
				'post_status' => (string) ( $postarr['post_status'] ?? 'publish' ),
			),
			$meta
		);
		$outer        = self::$saving;
		self::$saving = array(
			'post'     => isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0,
			'type'     => (string) $postarr['post_type'],
			'keys'     => array_keys( $meta ),
			'injected' => $injected,
			'shadowed' => self::shadowed( $injected ),
			'stack'    => array(),
		);
		self::overlay( $injected );
		add_action( 'save_post', array( self::class, 'guard_open' ), PHP_INT_MIN, 1 );
		add_action( 'save_post', array( self::class, 'guard_close' ), PHP_INT_MAX, 1 );
		add_action( 'added_post_meta', array( self::class, 'claim' ), PHP_INT_MIN, 3 );
		add_action( 'updated_post_meta', array( self::class, 'claim' ), PHP_INT_MIN, 3 );
		$rehooked = self::rehook_handler();
		try {
			return isset( $postarr['ID'] ) ? wp_update_post( wp_slash( $postarr ), true ) : wp_insert_post( wp_slash( $postarr ), true );
		} finally {
			if ( $rehooked && null !== self::$handler ) {
				remove_action( 'save_post', array( self::$handler, 'update_meeting' ), 10 );
			}
			if ( null === $outer ) {
				remove_action( 'save_post', array( self::class, 'guard_open' ), PHP_INT_MIN );
				remove_action( 'save_post', array( self::class, 'guard_close' ), PHP_INT_MAX );
				remove_action( 'added_post_meta', array( self::class, 'claim' ), PHP_INT_MIN );
				remove_action( 'updated_post_meta', array( self::class, 'claim' ), PHP_INT_MIN );
			}
			self::take_out( self::$saving['injected'], self::$saving['shadowed'] );
			self::$saving = $outer;
		}
	}

	private static function shadowed( array $injected ): array {
		$out = array();
		foreach ( array_merge( array_keys( $injected ), self::EROOM_WRITES ) as $key ) {
			$value = Request::posted_kept( $key );
			if ( null === $value ) {
				continue;
			}
			$out[ $key ] = is_string( $value ) && in_array( $key, array( 'post_type', 'post_status' ), true ) ? sanitize_key( $value ) : $value;
		}
		return $out;
	}

	private static function overlay( array $injected ): void {
		foreach ( $injected as $key => $value ) {
			$_POST[ $key ] = $value;
		}
	}

	private static function take_out( array $injected, array $shadowed ): void {
		foreach ( array_merge( array_keys( $injected ), self::EROOM_WRITES ) as $key ) {
			unset( $_POST[ $key ] );
		}
		foreach ( $shadowed as $key => $value ) {
			$_POST[ $key ] = wp_slash( $value );
		}
	}

	public static function claim( $meta_id, $post_id, $meta_key ): void {
		unset( $meta_id );
		if ( null === self::$saving || 0 !== self::$saving['post'] || ! in_array( (string) $meta_key, self::$saving['keys'], true ) ) {
			return;
		}
		if ( get_post_type( (int) $post_id ) === self::$saving['type'] ) {
			self::$saving['post'] = (int) $post_id;
		}
	}

	public static function guard_open( $post_id ): void {
		if ( null === self::$saving ) {
			return;
		}
		if ( (int) $post_id === self::$saving['post'] ) {
			self::$saving['stack'][] = false;
			return;
		}
		self::$saving['stack'][] = true;
		self::take_out( self::$saving['injected'], self::$saving['shadowed'] );
	}

	public static function guard_close( $post_id ): void {
		unset( $post_id );
		if ( null === self::$saving || array() === self::$saving['stack'] ) {
			return;
		}
		if ( array_pop( self::$saving['stack'] ) ) {
			self::overlay( self::$saving['injected'] );
		}
	}

	public static function remember_handler(): void {
		global $wp_filter;
		if ( ! isset( $wp_filter['save_post'] ) || ! $wp_filter['save_post'] instanceof \WP_Hook ) {
			return;
		}
		foreach ( (array) ( $wp_filter['save_post']->callbacks[10] ?? array() ) as $callback ) {
			$function = $callback['function'] ?? null;
			if ( is_array( $function ) && isset( $function[0], $function[1] ) && is_object( $function[0] ) && 'update_meeting' === $function[1] && is_a( $function[0], 'StmZoomPostTypes' ) ) {
				self::$handler = $function[0];
				return;
			}
		}
	}

	private static function rehook_handler(): bool {
		self::remember_handler();
		if ( null === self::$handler || false !== has_action( 'save_post', array( self::$handler, 'update_meeting' ) ) ) {
			return false;
		}
		add_action( 'save_post', array( self::$handler, 'update_meeting' ), 10 );
		return true;
	}

	public static function forget_handler(): void {
		self::$handler = null;
	}

	public static function set_meta( int $post_id, string $key, string $value ): void {
		if ( str_starts_with( $key, 'stm_' ) && self::is_type( (string) get_post_type( $post_id ) ) ) {
			update_post_meta( $post_id, $key, $value );
		}
	}
}
