<?php

namespace RoosterLMS\Account;

use RoosterLMS\Admin\Request as Posted;
use RoosterLMS\Blocks\Request;

defined( 'ABSPATH' ) || exit;

final class LoginPost {

	public const FIELD = 'rooster_lms_login_form';

	public const NONCE       = 'rooster_lms_login_form';
	public const NONCE_FIELD = 'rooster_lms_login_nonce';

	private const CREDENTIALS = array( 'incorrect_password', 'invalid_username', 'invalid_email', 'empty_username', 'empty_password', 'authentication_failed', 'invalid_login' );

	private static ?string $error = null;

	private static string $typed = '';

	private static string $back = '';

	public static function register(): void {
		add_action( 'wp_loaded', array( self::class, 'handle' ), 20 );
	}

	public static function handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method || ! Request::has( self::FIELD ) || is_admin() || wp_doing_ajax() ) {
			return;
		}
		nocache_headers();
		if ( ! Posted::posted_nonce_valid( self::NONCE_FIELD, self::NONCE ) ) {
			self::$error = __( 'The login form expired. Try again.', 'rooster-lms' );
			return;
		}
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$result = self::process(
			array(
				'log'         => Posted::posted_text( 'log', 200 ),
				'pwd'         => Posted::posted_password( 'pwd' ),
				'rememberme'  => '' !== Posted::posted_key( 'rememberme' ),
				'redirect_to' => Posted::posted_url( 'redirect_to' ),
			),
			$origin
		);
		if ( isset( $result['redirect'] ) ) {
			nocache_headers();
			wp_safe_redirect( $result['redirect'] );
			exit;
		}
		self::$error = $result['error'] ?? null;
		self::$typed = $result['typed'] ?? '';
		self::$back  = $result['back'] ?? '';
	}

	public static function process( array $post, string $origin = '' ): array {
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' !== $origin && strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) !== $home ) {
			return array(
				'error' => __( 'Log in from this site.', 'rooster-lms' ),
				'typed' => '',
				'back'  => '',
			);
		}
		$requested = is_string( $post['redirect_to'] ?? null ) ? esc_url_raw( (string) $post['redirect_to'] ) : '';
		$back      = wp_validate_redirect( $requested, '' );
		$redirect  = '' !== $back ? $back : home_url( '/' );
		if ( get_current_user_id() > 0 ) {
			return array( 'redirect' => $redirect );
		}
		$log = is_string( $post['log'] ?? null ) ? trim( (string) $post['log'] ) : '';
		$pwd = is_string( $post['pwd'] ?? null ) ? (string) $post['pwd'] : '';
		if ( '' === $log || '' === $pwd ) {
			return array(
				'error' => __( 'Enter your username or e-mail address and your password.', 'rooster-lms' ),
				'typed' => sanitize_text_field( $log ),
				'back'  => $back,
			);
		}
		$user = wp_signon(
			array(
				'user_login'    => $log,
				'user_password' => $pwd,
				'remember'      => ! empty( $post['rememberme'] ),
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			return array(
				'error' => self::message( $user ),
				'typed' => sanitize_text_field( $log ),
				'back'  => $back,
			);
		}
		$to = apply_filters( 'login_redirect', $redirect, $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
		return array( 'redirect' => wp_validate_redirect( is_string( $to ) ? $to : '', home_url( '/' ) ) );
	}

	private static function message( \WP_Error $error ): string {
		$code = (string) $error->get_error_code();
		if ( '' === $code || in_array( $code, self::CREDENTIALS, true ) ) {
			return __( 'The username, e-mail address or password is not correct.', 'rooster-lms' );
		}
		$text = trim( wp_strip_all_tags( (string) $error->get_error_message(), true ) );
		return '' !== $text ? $text : __( 'The username, e-mail address or password is not correct.', 'rooster-lms' );
	}

	public static function error(): ?string {
		return self::$error;
	}

	public static function typed(): string {
		return self::$typed;
	}

	public static function back(): string {
		return self::$back;
	}

	public static function error_html(): string {
		return null === self::$error ? '' : '<div class="rooster-lms-notice rooster-lms-notice--destructive rooster-lms-account__error" role="alert">' . esc_html( self::$error ) . '</div>';
	}

	public static function fields(): string {
		return wp_nonce_field( self::NONCE, self::NONCE_FIELD, false, false );
	}

	public static function target( string $url ): string {
		return add_query_arg( self::FIELD, '1', $url );
	}

	public static function dialog_action(): string {
		return AccountUrls::has_page() ? self::target( AccountUrls::url() ) : wp_login_url();
	}

	public static function to_this_page( string $form ): string {
		$here = esc_url( self::target( Request::url( array(), array( self::FIELD ) ) ) );
		$form = (string) preg_replace_callback( '/(<form\b[^>]*\baction=")[^"]*(")/', static fn( array $m ): string => $m[1] . $here . $m[2], $form, 1 );
		$at   = strrpos( $form, '</form>' );
		return false === $at ? $form : substr( $form, 0, $at ) . self::fields() . substr( $form, $at );
	}

	public static function reset(): void {
		self::$error = null;
		self::$typed = '';
		self::$back  = '';
	}
}
