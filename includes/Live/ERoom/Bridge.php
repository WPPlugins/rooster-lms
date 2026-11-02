<?php

namespace RoosterLMS\Live\ERoom;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ERoom\Reader;
use RoosterLMS\Live\Providers\ERoomProvider;
use RoosterLMS\Live\SessionService;
use RoosterLMS\Live\SessionState;
use RoosterLMS\UI\Assets;

defined( 'ABSPATH' ) || exit;

final class Bridge {

	public const SHORTCODES = array( 'stm_zoom_conference', 'stm_zoom_webinar', 'stm_zoom_conference_grid' );

	public const GUARD = 'rooster-lms-live-eroom-guard';

	public const EROOM_COUNTDOWN = 'stm_jquery.countdown';

	public const SIGN_PATH = 'admin-ajax.php?action=stm_zoom_meeting_sign';

	public const SIGN_NONCE_ARG = '_rlsign';

	public const SIGN_NONCE_ACTION = 'rooster_lms_eroom_sign';

	private static bool $hooked = false;

	private static array $touched = array();

	public function register(): void {
		add_action( 'init', array( self::class, 'boot' ), 0 );
	}

	public static function boot(): void {
		if ( ERoom::active() ) {
			self::hooks();
			ERoom::remember_handler();
		}
	}

	public static function hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'save_post', array( self::class, 'on_save' ), 200, 2 );
		add_action( 'trashed_post', array( self::class, 'on_trash' ) );
		add_action( 'before_delete_post', array( self::class, 'on_trash' ) );
		add_action( 'untrashed_post', array( self::class, 'on_untrash' ) );
		add_action( 'added_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_meta' ), 10, 3 );
		add_action( 'shutdown', array( self::class, 'on_shutdown' ), 5 );
		add_filter( 'do_shortcode_tag', array( self::class, 'after_shortcode' ), -1000, 2 );
		add_action( 'wp_ajax_stm_zoom_meeting_sign', array( self::class, 'guard_signature' ), 0, 0 );
		add_action( 'wp_ajax_nopriv_stm_zoom_meeting_sign', array( self::class, 'guard_signature' ), 0, 0 );
		add_filter( 'admin_url', array( self::class, 'sign_endpoint' ), 10, 2 );
		add_filter( 'template_include', array( self::class, 'meeting_view' ), PHP_INT_MAX );
	}

	public static function unhook(): void {
		self::$hooked  = false;
		self::$touched = array();
		remove_action( 'save_post', array( self::class, 'on_save' ), 200 );
		remove_action( 'trashed_post', array( self::class, 'on_trash' ) );
		remove_action( 'before_delete_post', array( self::class, 'on_trash' ) );
		remove_action( 'untrashed_post', array( self::class, 'on_untrash' ) );
		remove_action( 'added_post_meta', array( self::class, 'on_meta' ), 10 );
		remove_action( 'updated_post_meta', array( self::class, 'on_meta' ), 10 );
		remove_action( 'shutdown', array( self::class, 'on_shutdown' ), 5 );
		remove_filter( 'do_shortcode_tag', array( self::class, 'after_shortcode' ), -1000 );
		remove_action( 'wp_ajax_stm_zoom_meeting_sign', array( self::class, 'guard_signature' ), 0 );
		remove_action( 'wp_ajax_nopriv_stm_zoom_meeting_sign', array( self::class, 'guard_signature' ), 0 );
		remove_filter( 'admin_url', array( self::class, 'sign_endpoint' ), 10 );
		remove_filter( 'template_include', array( self::class, 'meeting_view' ), PHP_INT_MAX );
		remove_filter( 'clean_url', array( self::class, 'sign_endpoint_printed' ), 10 );
	}

	public static function on_save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		$post    = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! ERoom::is_type( (string) $post->post_type ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ERoomProvider::writing() || Linker::linking() ) {
			unset( self::$touched[ $post_id ] );
			return;
		}
		if ( isset( self::$touched[ $post_id ] ) ) {
			unset( self::$touched[ $post_id ] );
			self::correct( $post_id );
		}
		self::sync( $post_id, (string) $post->post_status );
	}

	public static function on_trash( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! ERoom::is_type( (string) get_post_type( $post_id ) ) || ERoomProvider::writing() || Linker::linking() ) {
			return;
		}
		$session = Services::live_session_repo()->by_eroom_post( $post_id );
		if ( null === $session || SessionState::TRASHED === $session->state || ! Linker::linked( $session ) ) {
			return;
		}
		Linker::quiet(
			static function () use ( $session, $post_id ): void {
				try {
					Services::live_sessions()->trash( $session->id, Actor::system() );
				} catch ( \Throwable $e ) {
					SessionService::log( 'eRoom trash sync failed for post ' . $post_id, $e );
				}
			}
		);
	}

	public static function on_untrash( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ERoom::is_type( (string) get_post_type( $post_id ) ) && ! ERoomProvider::writing() ) {
			self::sync( $post_id, (string) get_post_status( $post_id ) );
		}
	}

	public static function on_meta( $meta_id, $post_id, $meta_key ): void {
		if ( ERoom::META_ZOOM_DATA === $meta_key && ! ERoomProvider::writing() && ERoom::is_type( (string) get_post_type( (int) $post_id ) ) ) {
			self::$touched[ (int) $post_id ] = true;
		}
	}

	public static function pending(): array {
		return array_keys( self::$touched );
	}

	public static function on_shutdown(): void {
		$touched       = array_keys( self::$touched );
		self::$touched = array();
		foreach ( $touched as $post_id ) {
			self::correct( $post_id );
			self::sync( $post_id, (string) get_post_status( $post_id ) );
		}
	}

	public static function correct( int $post_id ): bool {
		$service = get_post_meta( $post_id, ERoom::META_SERVICE, true );
		if ( '' !== $service && 'zoom' !== $service ) {
			return false;
		}
		$zoom  = get_post_meta( $post_id, ERoom::META_ZOOM_DATA, true );
		$start = is_array( $zoom ) ? Reader::zoom_start( $zoom ) : null;
		if ( null === $start ) {
			return false;
		}
		$zone    = Reader::zone_of( get_post_meta( $post_id, 'stm_timezone', true ), Reader::zone_of( $zoom['timezone'] ?? null, Reader::site_zone() ) );
		$local   = \RoosterLMS\Live\Schedule::local_of_utc( $start, $zone );
		$date    = ERoom::date_ms( $local );
		$time    = substr( $local, 11, 5 );
		$changed = false;
		if ( (string) get_post_meta( $post_id, 'stm_date', true ) !== $date ) {
			ERoom::set_meta( $post_id, 'stm_date', $date );
			$changed = true;
		}
		if ( (string) get_post_meta( $post_id, 'stm_time', true ) !== $time ) {
			ERoom::set_meta( $post_id, 'stm_time', $time );
			$changed = true;
		}
		return $changed;
	}

	public static function after_shortcode( $output, $tag ) {
		if ( in_array( $tag, self::SHORTCODES, true ) && is_string( $output ) && str_contains( $output, 'stm_zooom_countdown' ) ) {
			self::enqueue_guard();
		}
		return $output;
	}

	public static function sign_endpoint( $url, $path = '' ) {
		if ( ! is_string( $url ) || self::SIGN_PATH !== $path ) {
			return $url;
		}
		return add_query_arg( self::SIGN_NONCE_ARG, wp_create_nonce( self::SIGN_NONCE_ACTION ), $url );
	}

	public static function meeting_view( $template ) {
		if ( is_string( $template ) && str_ends_with( str_replace( '\\', '/', $template ), '/single/meeting_view.php' ) ) {
			add_filter( 'clean_url', array( self::class, 'sign_endpoint_printed' ), 10, 2 );
		}
		return $template;
	}

	public static function sign_endpoint_printed( $good, $original = '' ) {
		unset( $original );
		if ( ! is_string( $good ) || ! str_contains( $good, self::SIGN_NONCE_ARG ) ) {
			return $good;
		}
		$fixed = preg_replace( '#(/admin-ajax\.php\?action=stm_zoom_meeting_sign)&\#038;(' . self::SIGN_NONCE_ARG . '=[0-9a-f]+)$#', '$1&$2', $good );
		if ( ! is_string( $fixed ) || $fixed === $good ) {
			return $good;
		}
		remove_filter( 'clean_url', array( self::class, 'sign_endpoint_printed' ), 10 );
		return $fixed;
	}

	public static function guard_signature( $raw = null ): void {
		if ( ! check_ajax_referer( self::SIGN_NONCE_ACTION, self::SIGN_NONCE_ARG, false ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Reload it.', 'rooster-lms' ) ), 403 );
		}
		$request = map_deep( (array) json_decode( is_string( $raw ) ? $raw : (string) file_get_contents( 'php://input' ), true ), 'sanitize_text_field' );
		if ( array() === $request ) {
			return;
		}
		$post_id    = absint( $request['postId'] ?? 0 );
		$requested  = absint( $request['role'] ?? 0 );
		$user_name  = is_string( $request['userName'] ?? null ) ? $request['userName'] : '';
		$user_email = is_string( $request['userEmail'] ?? null ) ? sanitize_email( $request['userEmail'] ) : '';
		unset( $request );
		if ( 0 === $post_id ) {
			return;
		}
		if ( ! self::may_join( $post_id, get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot join this meeting.', 'rooster-lms' ) ), 403 );
		}
		if ( self::signing_role( $requested, $post_id, get_current_user_id() ) === $requested ) {
			return;
		}
		if ( ! class_exists( 'StmZoomSignature' ) || ! method_exists( 'StmZoomSignature', 'generate_meeting_data' ) ) {
			wp_send_json_error( array( 'message' => 'Invalid meeting.' ), 400 );
		}
		$result = \StmZoomSignature::generate_meeting_data( $post_id, 0, $user_name, $user_email );
		if ( ! is_array( $result ) || empty( $result['success'] ) ) {
			wp_send_json_error( array( 'message' => is_array( $result ) && is_string( $result['message'] ?? null ) ? $result['message'] : 'Invalid meeting.' ), 400 );
		}
		unset( $result['success'] );
		wp_send_json_success( $result );
	}

	public static function may_join( int $post_id, int $user_id ): bool {
		$session = Services::live_session_repo()->by_eroom_post( $post_id );
		if ( null === $session || SessionState::TRASHED === $session->state ) {
			return true;
		}
		$visibility = Services::live_visibility();
		return $visibility->can_edit( $session, $user_id ) || $visibility->can_join( $session, $user_id );
	}

	public static function signing_role( int $requested, int $post_id, int $user_id ): int {
		if ( 0 === $requested ) {
			return 0;
		}
		return $user_id > 0 && user_can( $user_id, 'edit_post', $post_id ) ? $requested : 0;
	}

	public static function enqueue_guard(): void {
		if ( wp_script_is( self::GUARD, 'enqueued' ) ) {
			return;
		}
		if ( ! wp_script_is( self::GUARD, 'registered' ) ) {
			wp_register_script( self::GUARD, plugins_url( 'assets/ui/live-eroom-guard.js', ROOSTER_LMS_FILE ), array( 'jquery', self::EROOM_COUNTDOWN ), Assets::ver( 'live-eroom-guard.js' ), array( 'in_footer' => true ) );
			wp_add_inline_script(
				self::GUARD,
				'window.roosterLmsEroomGuard = ' . wp_json_encode( array( 'started' => __( 'The meeting has started.', 'rooster-lms' ) ) ) . ';',
				'before'
			);
		}
		wp_enqueue_script( self::GUARD );
	}

	private static function sync( int $post_id, string $status ): void {
		try {
			if ( 'publish' === $status ) {
				Linker::link( $post_id, Actor::system() );
				return;
			}
			$session = Services::live_session_repo()->by_eroom_post( $post_id );
			if ( null !== $session && SessionState::ACTIVE === $session->state && Linker::linked( $session ) ) {
				Linker::quiet( static fn() => Services::live_sessions()->cancel( $session->id, Actor::system() ) );
			}
		} catch ( \Throwable $e ) {
			SessionService::log( 'eRoom sync failed for post ' . $post_id, $e );
		}
	}
}
