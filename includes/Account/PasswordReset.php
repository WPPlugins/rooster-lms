<?php

namespace RoosterLMS\Account;

use RoosterLMS\Admin\Request as Posted;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Registration\Front\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class PasswordReset {

	public const VIEW_ARG = 'rl_password';

	public const LOGIN_ARG = 'rl_login';
	public const KEY_ARG   = 'rl_key';

	public const FIELD       = 'rooster_lms_password_form';
	public const NONCE       = 'rooster_lms_password_form';
	public const NONCE_FIELD = 'rooster_lms_password_nonce';

	private static ?string $error = null;

	private static string $field = '';

	private static string $typed = '';

	public static function register(): void {
		add_action( 'wp_loaded', array( self::class, 'handle' ), 20 );
	}

	public static function lost_url( string $back = '' ): string {
		$base = AccountUrls::page_url();
		return '' === $base ? wp_lostpassword_url( $back ) : add_query_arg( self::VIEW_ARG, 'lost', $base );
	}

	public static function reset_url( string $login, string $key ): string {
		$base = AccountUrls::page_url();
		if ( '' === $base ) {
			return '';
		}
		return add_query_arg(
			array(
				self::VIEW_ARG  => 'reset',
				self::LOGIN_ARG => rawurlencode( $login ),
				self::KEY_ARG   => rawurlencode( $key ),
			),
			$base
		);
	}

	public static function view(): string {
		$view = Request::key( self::VIEW_ARG );
		return in_array( $view, array( 'lost', 'sent', 'reset', 'done' ), true ) && AccountUrls::has_page() ? $view : '';
	}

	public static function handle(): void {
		if ( is_admin() || wp_doing_ajax() || ! Request::has( self::VIEW_ARG ) ) {
			return;
		}
		nocache_headers();
		if ( ( Request::has( self::KEY_ARG ) || 'reset' === Request::key( self::VIEW_ARG ) ) && ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method || ! Request::has( self::FIELD ) || ! AccountUrls::has_page() ) {
			return;
		}
		if ( ! Posted::posted_nonce_valid( self::NONCE_FIELD, self::NONCE ) ) {
			self::$error = __( 'The form expired. Try again.', 'rooster-lms' );
			return;
		}
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$origin = 'null' === $origin ? '' : esc_url_raw( $origin );
		if ( 'reset' === Posted::posted_key( 'rl_step' ) ) {
			$result = self::process_reset(
				array(
					'login' => Posted::posted_text( self::LOGIN_ARG, 200 ),
					'key'   => Posted::posted_text( self::KEY_ARG, 100 ),
					'pass1' => Posted::posted_password( 'pass1' ),
					'pass2' => Posted::posted_password( 'pass2' ),
				),
				$origin
			);
		} else {
			$result = self::process_ask( Posted::posted_text( 'user_login', 200 ), RateLimiter::client_ip(), $origin );
		}
		if ( isset( $result['redirect'] ) ) {
			wp_safe_redirect( $result['redirect'] );
			exit;
		}
		self::$error = $result['error'] ?? null;
		self::$field = $result['field'] ?? '';
		self::$typed = $result['typed'] ?? '';
	}

	public static function process_ask( string $login, string $ip, string $origin = '' ): array {
		$login = trim( $login );
		if ( ! self::same_site( $origin ) ) {
			return array( 'error' => __( 'Ask from this site.', 'rooster-lms' ) );
		}
		if ( '' === $login ) {
			return array(
				'error' => __( 'Enter your username or e-mail address.', 'rooster-lms' ),
				'field' => 'user_login',
			);
		}
		$limits = self::limits();
		if ( '' !== $ip && ! RateLimiter::hit( array( 'password-ip:' . $ip => $limits['ip'] ) ) ) {
			return array(
				'error' => __( 'Too many requests from here. Try again in an hour.', 'rooster-lms' ),
				'typed' => $login,
			);
		}
		$user    = is_email( $login ) ? get_user_by( 'email', $login ) : false;
		$user    = $user ? $user : get_user_by( 'login', $login );
		$subject = $user ? 'password-user:' . $user->ID : 'password-login:' . strtolower( $login );
		if ( RateLimiter::hit( array( $subject => $limits['account'] ) ) && $user ) {
			self::send( $login );
		}
		return array( 'redirect' => add_query_arg( self::VIEW_ARG, 'sent', AccountUrls::page_url() ) );
	}

	public static function process_reset( array $post, string $origin = '' ): array {
		if ( ! self::same_site( $origin ) ) {
			return array( 'error' => __( 'Ask from this site.', 'rooster-lms' ) );
		}
		$user = self::user_of_key( (string) ( $post['login'] ?? '' ), (string) ( $post['key'] ?? '' ) );
		if ( null === $user ) {
			return array( 'invalid' => true );
		}
		$pass1 = (string) ( $post['pass1'] ?? '' );
		$pass2 = (string) ( $post['pass2'] ?? '' );
		if ( '' === $pass1 ) {
			return array(
				'error' => __( 'Enter a new password.', 'rooster-lms' ),
				'field' => 'pass1',
			);
		}
		if ( $pass1 !== $pass2 ) {
			return array(
				'error' => __( 'The two passwords are not the same.', 'rooster-lms' ),
				'field' => 'pass2',
			);
		}
		$errors = new \WP_Error();
		do_action( 'validate_password_reset', $errors, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core action: a strength rule applies here too.
		if ( $errors->has_errors() ) {
			return array(
				'error' => trim( wp_strip_all_tags( (string) $errors->get_error_message(), true ) ),
				'field' => 'pass1',
			);
		}
		reset_password( $user, $pass1 );
		return array( 'redirect' => add_query_arg( self::VIEW_ARG, 'done', AccountUrls::page_url() ) );
	}

	public static function user_of_key( string $login, string $key ): ?\WP_User {
		$key = (string) preg_replace( '/[^A-Za-z0-9]/', '', $key );
		if ( '' === $login || '' === $key ) {
			return null;
		}
		$user = check_password_reset_key( $key, $login );
		return $user instanceof \WP_User ? $user : null;
	}

	public static function card(): string {
		$view = self::view();
		if ( '' === $view || 'done' === $view ) {
			return '';
		}
		Interactivity::no_page_cache();
		if ( 'sent' === $view ) {
			return self::frame(
				__( 'Check your e-mail', 'rooster-lms' ),
				Markup::notice( __( 'If an account matches what you entered, we have e-mailed it a link to choose a new password. The link works once.', 'rooster-lms' ), 'success' )
				. self::links( true )
			);
		}
		if ( 'reset' === $view ) {
			$login = self::link_value( self::LOGIN_ARG );
			$key   = self::link_value( self::KEY_ARG );
			$user  = self::user_of_key( $login, $key );
			if ( null === $user ) {
				return self::frame(
					__( 'Reset your password', 'rooster-lms' ),
					Markup::notice_html( esc_html__( 'This link has expired or has already been used.', 'rooster-lms' ) . ' <a href="' . esc_url( self::lost_url() ) . '">' . esc_html__( 'Ask for a new link', 'rooster-lms' ) . '</a>', 'destructive', array( 'role' => 'alert' ) )
					. self::links( false )
				);
			}
			return self::frame( __( 'Choose a new password', 'rooster-lms' ), self::reset_form( $user, $login, $key ) . self::links( false ) );
		}
		return self::frame(
			__( 'Reset your password', 'rooster-lms' ),
			'<p class="rooster-lms-account-page__hint">' . esc_html__( 'Enter your username or e-mail address and we will e-mail you a link to choose a new password.', 'rooster-lms' ) . '</p>'
			. self::ask_form() . self::links( false )
		);
	}

	public static function done_notice(): string {
		return 'done' === self::view() ? Markup::notice( __( 'Your new password is saved. Log in with it.', 'rooster-lms' ), 'success' ) : '';
	}

	public static function limits(): array {
		$limits = apply_filters(
			'rooster_lms_password_reset_limits',
			array(
				'ip'      => 10,
				'account' => 3,
			)
		);
		return array(
			'ip'      => max( 1, (int) ( is_array( $limits ) ? ( $limits['ip'] ?? 10 ) : 10 ) ),
			'account' => max( 1, (int) ( is_array( $limits ) ? ( $limits['account'] ?? 3 ) : 3 ) ),
		);
	}

	public static function reset(): void {
		self::$error = null;
		self::$field = '';
		self::$typed = '';
	}

	private static function send( string $login ): void {
		$swap = static function ( $message, $key, $user_login ) {
			$core = network_site_url( 'wp-login.php?login=' . rawurlencode( (string) $user_login ) . '&key=' . $key . '&action=rp', 'login' );
			$ours = self::reset_url( (string) $user_login, (string) $key );
			return is_string( $message ) && '' !== $ours ? str_replace( $core, $ours, $message ) : $message;
		};
		add_filter( 'retrieve_password_message', $swap, 99, 3 );
		retrieve_password( $login );
		remove_filter( 'retrieve_password_message', $swap, 99 );
	}

	private static function same_site( string $origin ): bool {
		return '' === $origin || strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	private static function link_value( string $arg ): string {
		return \RoosterLMS\Blocks\Request::link_text( $arg, 200 );
	}

	private static function frame( string $title, string $body ): string {
		return '<div class="rooster-lms-card rooster-lms-account-page__login rooster-lms-account-page__password"><div class="rooster-lms-card__body">'
			. '<h2 class="rooster-lms-account-page__title">' . esc_html( $title ) . '</h2>' . $body . '</div></div>';
	}

	private static function ask_form(): string {
		return self::form(
			'ask',
			self::field_html( 'user_login', 'text', __( 'Username or e-mail address', 'rooster-lms' ), 'username', self::$typed ),
			__( 'Send the link', 'rooster-lms' )
		);
	}

	private static function reset_form( \WP_User $user, string $login, string $key ): string {
		$fields = '<p class="rooster-lms-account-page__hint">' . esc_html(
			/* translators: %s: the account's username. */
			sprintf( __( 'For the account %s.', 'rooster-lms' ), $user->user_login )
		) . '</p>'
			. '<input type="hidden" name="' . esc_attr( self::LOGIN_ARG ) . '" value="' . esc_attr( $login ) . '">'
			. '<input type="hidden" name="' . esc_attr( self::KEY_ARG ) . '" value="' . esc_attr( $key ) . '">'
			. '<input class="rooster-lms-account-page__manager" type="text" name="username" value="' . esc_attr( $user->user_login ) . '" autocomplete="username" hidden>'
			. self::field_html( 'pass1', 'password', __( 'New password', 'rooster-lms' ), 'new-password' )
			. self::field_html( 'pass2', 'password', __( 'Confirm the new password', 'rooster-lms' ), 'new-password' );
		return self::form( 'reset', $fields, __( 'Save the new password', 'rooster-lms' ), self::reset_url( $login, $key ) );
	}

	private static function form( string $step, string $fields, string $submit, string $here = '' ): string {
		$here  = '' !== $here ? $here : self::lost_url();
		$error = null !== self::$error && '' === self::$field
			? '<div class="rooster-lms-notice rooster-lms-notice--destructive rooster-lms-account__error" role="alert">' . esc_html( self::$error ) . '</div>'
			: '';
		return $error . '<form class="rooster-lms-account-page__password-form" id="rooster-lms-password-' . esc_attr( $step ) . '" method="post" action="' . esc_url( add_query_arg( self::FIELD, '1', $here ) ) . '" novalidate>'
			. $fields
			. '<input type="hidden" name="rl_step" value="' . esc_attr( $step ) . '">'
			. wp_nonce_field( self::NONCE, self::NONCE_FIELD, false, false )
			. '<p class="login-submit"><button type="submit" class="rooster-lms-button rooster-lms-button--primary wp-element-button">' . esc_html( $submit ) . '</button></p>'
			. '</form>';
	}

	private static function field_html( string $name, string $type, string $label, string $autocomplete, string $value = '' ): string {
		$id      = 'rooster-lms-password-' . $name;
		$invalid = null !== self::$error && self::$field === $name;
		$class   = 'password' === $type ? 'login-password' : 'login-username';
		return '<p class="' . esc_attr( $class ) . '"><label class="rooster-lms-account-page__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '" class="input rooster-lms-account-page__input" autocomplete="' . esc_attr( $autocomplete ) . '" required'
			. ( 'password' !== $type && '' !== $value ? ' value="' . esc_attr( $value ) . '"' : '' )
			. ( $invalid ? ' aria-invalid="true" aria-describedby="' . esc_attr( $id ) . '-error" autofocus' : '' ) . '>'
			. ( $invalid ? '<span class="rooster-lms-field__error" id="' . esc_attr( $id ) . '-error">' . esc_html( (string) self::$error ) . '</span>' : '' )
			. '</p>';
	}

	private static function links( bool $again ): string {
		$html = '<p class="rooster-lms-account-page__login-links"><a class="rooster-lms-account-page__login-link" href="' . esc_url( AccountUrls::page_url() ) . '">' . esc_html__( 'Back to log in', 'rooster-lms' ) . '</a>';
		if ( $again ) {
			$html .= ' <a class="rooster-lms-account-page__login-link" href="' . esc_url( self::lost_url() ) . '">' . esc_html__( 'Ask again', 'rooster-lms' ) . '</a>';
		}
		return $html . '</p>';
	}
}
