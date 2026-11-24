<?php

namespace RoosterLMS\Live\MaterialQr;

use RoosterLMS\Admin\Request;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Invitations\RsvpPage;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Registration\Front\RateLimiter;

defined( 'ABSPATH' ) || exit;

final class SignInLink {

	public const VAR = 'rl_signin';

	public const TO = 'rl_to';

	public const EMAIL = 'rl_email';

	public const BIND = 'rl_bind';

	public const COOKIE = 'rooster_lms_signin';

	public const NONCE = 'rooster_lms_signin_ask';

	public const CONFIRM_NONCE = 'rooster_lms_signin_confirm_';

	public const TTL = 900;

	public const RATE = 300;

	public const IP_LIMIT = 5;

	public const SITE_LIMIT = 200;

	public const LIMIT_WINDOW = HOUR_IN_SECONDS;

	public const TRANSIENT_PREFIX = 'rooster_lms_signin_';

	public const USED_PREFIX = 'rooster_lms_signin_used_';

	private const SITE_TRANSIENT = 'rooster_lms_signin_site';

	private const OUTBOX_MAX = 3;

	private static bool $registered = false;

	private static array $outbox = array();

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	public static function ask_url( string $to ): string {
		return self::with_args( 'ask', $to );
	}

	private static function with_args( string $var, string $to ): string {
		return add_query_arg(
			array(
				self::VAR => $var,
				self::TO  => $to,
			),
			home_url( '/' )
		);
	}

	public static function destination( string $to ): string {
		if ( str_starts_with( $to, 'm.' ) && MaterialQrService::valid_code( substr( $to, 2 ) ) ) {
			return MaterialQrService::url( substr( $to, 2 ) );
		}
		if ( 1 === preg_match( '/^c\.((\d{1,20})\.[0-9a-f]{32})$/', $to, $m ) ) {
			$o = Services::live_session_repo()->occurrence( (int) $m[2] );
			$s = null === $o ? null : Services::live_session_repo()->get( $o->session_id );
			if ( null !== $s ) {
				return Links::checkin( $s, $m[1] );
			}
		}
		return home_url( '/' );
	}

	public static function link( int $user_id, string $to ): string {
		$expires = Clock::timestamp() + self::TTL;
		$random  = bin2hex( random_bytes( 6 ) );
		return self::with_args( $user_id . '.' . $expires . '.' . $random . '.' . self::sign( $user_id, $expires, $random, $to ), $to );
	}

	public static function request( string $email, string $to ): bool {
		$email = sanitize_email( $email );
		if ( '' === $email || ! self::take( self::ip_transient(), self::IP_LIMIT ) ) {
			return false;
		}
		if ( array() === self::$outbox ) {
			add_action( 'shutdown', array( self::class, 'flush' ), 100 );
		}
		if ( count( self::$outbox ) < self::OUTBOX_MAX ) {
			self::$outbox[] = array( $email, $to );
		}
		return true;
	}

	public static function flush(): int {
		$queue        = self::$outbox;
		self::$outbox = array();
		remove_action( 'shutdown', array( self::class, 'flush' ), 100 );
		if ( array() === $queue ) {
			return 0;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		$sent = 0;
		foreach ( $queue as $ask ) {
			$sent += self::deliver( $ask[0], $ask[1] ) ? 1 : 0;
		}
		return $sent;
	}

	public static function deliver( string $email, string $to ): bool {
		$email = sanitize_email( $email );
		$user  = '' !== $email ? get_user_by( 'email', $email ) : false;
		if ( ! $user instanceof \WP_User || self::staff( (int) $user->ID ) ) {
			return false;
		}
		$rate = self::TRANSIENT_PREFIX . 'rate_' . (int) $user->ID;
		if ( false !== get_transient( $rate ) || ! self::take( self::SITE_TRANSIENT, self::SITE_LIMIT ) ) {
			return false;
		}
		set_transient( $rate, 1, self::RATE );
		$link = self::link( (int) $user->ID, $to );
		$lang = Services::notifier()->language_of( (int) $user->ID, 0 );
		return (bool) \RoosterLMS\I18n\Switcher::with(
			$lang,
			static function () use ( $user, $link, $lang ): bool {
				$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
				/* translators: %s: site name. */
				$subject = sprintf( __( '[%s] Your sign-in link', 'rooster-lms' ), $site );
				$p       = static fn( string $text, string $style = 'margin:0 0 12px;' ): string => '<p style="' . $style . '">' . esc_html( $text ) . '</p>';
				$body    = $p( __( 'Open this link to sign in and go back to what you scanned:', 'rooster-lms' ) )
					. '<p style="margin:16px 0 20px;"><a data-rl-notrack="1" href="' . esc_url( $link ) . '" style="display:inline-block;padding:10px 18px;border-radius:6px;background:#2a69b8;color:#ffffff;text-decoration:none;font-weight:600;">' . esc_html__( 'Log in', 'rooster-lms' ) . '</a></p>'
					. $p( __( 'The link works once, for 15 minutes. If you did not ask for it, ignore this e-mail.', 'rooster-lms' ), 'margin:16px 0 0;font-size:12px;color:#646970;' );
				return Services::notifier()->deliver( (string) $user->user_email, $subject, Services::branded_renderer()->render( 0, $lang, $subject, $body ), 0, $lang );
			}
		);
	}

	private static function take( string $name, int $limit ): bool {
		$now   = Clock::timestamp();
		$entry = get_transient( $name );
		$entry = is_array( $entry ) && (int) ( $entry[1] ?? 0 ) > $now ? array( (int) ( $entry[0] ?? 0 ), (int) $entry[1] ) : array( 0, $now + self::LIMIT_WINDOW );
		if ( $entry[0] >= $limit ) {
			return false;
		}
		++$entry[0];
		set_transient( $name, $entry, max( 1, $entry[1] - $now ) );
		return true;
	}

	private static function ip_transient(): string {
		return self::TRANSIENT_PREFIX . 'ip_' . substr( wp_hash( 'rl_signin|' . RateLimiter::client_ip() ), 0, 20 );
	}

	public static function consume( string $token, string $to ): int {
		if ( 1 !== preg_match( '/^(\d{1,20})\.(\d{10})\.([0-9a-f]{12})\.([0-9a-f]{32})$/', $token, $m ) ) {
			return 0;
		}
		$user_id = (int) $m[1];
		$expires = (int) $m[2];
		if ( $expires < Clock::timestamp() || $expires > Clock::timestamp() + self::TTL || self::staff( $user_id ) ) {
			return 0;
		}
		if ( ! hash_equals( self::sign( $user_id, $expires, $m[3], $to ), $m[4] ) ) {
			return 0;
		}
		global $wpdb;
		$won = Db::query( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::USED_PREFIX . substr( hash( 'sha256', $token ), 0, 40 ), (string) $expires, 'off' );
		return 1 === $won ? $user_id : 0;
	}

	public static function purge(): int {
		global $wpdb;
		return max( 0, Db::query( 'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 1000', $wpdb->options, $wpdb->esc_like( self::USED_PREFIX ) . '%', Clock::timestamp() ) );
	}

	public static function bind( string $token, string $cookie ): string {
		return hash_hmac( 'sha256', 'signin-bind|' . $token . '|' . $cookie, wp_salt( 'nonce' ) );
	}

	public static function confirm_page( string $token, string $to ): array {
		$cookie = bin2hex( random_bytes( 16 ) );
		return array(
			'cookie' => $cookie,
			'html'   => '<h1>' . esc_html__( 'Sign in', 'rooster-lms' ) . '</h1><form method="post" action="' . esc_url( self::with_args( $token, $to ) ) . '">'
				. '<input type="hidden" name="' . esc_attr( self::BIND ) . '" value="' . esc_attr( self::bind( $token, $cookie ) ) . '" />'
				. wp_nonce_field( self::CONFIRM_NONCE . $token, '_wpnonce', false, false )
				. '<button type="submit" class="rl-rsvp__btn">' . esc_html__( 'Sign in', 'rooster-lms' ) . '</button></form>',
		);
	}

	public static function post_allowed( string $token, string $cookie, string $field, string $origin, string $referer ): bool {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $cookie ) || '' === $field || ! hash_equals( self::bind( $token, $cookie ), $field ) ) {
			return false;
		}
		$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( '' === $home ) {
			return false;
		}
		$from = '' !== $origin ? $origin : $referer;
		if ( '' === $from || 'null' === $from ) {
			return false;
		}
		return strtolower( (string) wp_parse_url( $from, PHP_URL_HOST ) ) === $home;
	}

	public static function sign_in( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, false );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core action, fired as wp_signon() fires it.
	}

	public function serve(): void {
		$var = Links::token_arg( self::VAR );
		if ( '' === $var ) {
			return;
		}
		$to   = Links::token_arg( self::TO );
		$post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) );
		foreach ( RsvpPage::HEADERS as $name => $value ) {
			header( $name . ': ' . $value );
		}
		nocache_headers();
		if ( 'ask' === $var ) {
			if ( $post && Request::posted_nonce_valid( '_wpnonce', self::NONCE ) ) {
				self::request( Request::posted_text( self::EMAIL ), $to );
				self::page( '<h1>' . esc_html__( 'Check your e-mail', 'rooster-lms' ) . '</h1><p>' . esc_html__( 'If an account uses this address, we sent it a sign-in link. It works once, for 15 minutes.', 'rooster-lms' ) . '</p>' );
			}
			self::page( self::ask_html( $to ) );
		}
		if ( ! $post ) {
			$confirm = self::confirm_page( $var, $to );
			self::set_cookie( $confirm['cookie'], Clock::timestamp() + self::TTL );
			header( 'Referrer-Policy: same-origin' );
			self::page( $confirm['html'], 'same-origin' );
		}
		$cookie  = isset( $_COOKIE[ self::COOKIE ] ) && is_string( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		$origin  = isset( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$referer = isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ) ) : '';
		$bind    = Request::posted_nonce_valid( '_wpnonce', self::CONFIRM_NONCE . $var ) ? Request::posted_text( self::BIND, 64 ) : '';
		$user_id = self::post_allowed( $var, $cookie, $bind, $origin, $referer ) ? self::consume( $var, $to ) : 0;
		if ( $user_id <= 0 ) {
			status_header( 410 );
			self::page( '<h1>' . esc_html__( 'This link does not work', 'rooster-lms' ) . '</h1><p>' . esc_html__( 'Sign-in links work once, for 15 minutes. Scan the code again to ask for a new one.', 'rooster-lms' ) . '</p>' );
		}
		self::set_cookie( '', 1 );
		self::sign_in( $user_id );
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( self::destination( $to ) ), 303, 'Rooster LMS' );
		exit;
	}

	private static function set_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'COOKIEPATH' ) && '' !== (string) COOKIEPATH ? (string) COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	public static function ask_html( string $to ): string {
		return '<h1>' . esc_html__( 'Get a sign-in link', 'rooster-lms' ) . '</h1><p>' . esc_html__( 'No password at hand? Type the e-mail address of your account: we send you a link that signs you in once.', 'rooster-lms' ) . '</p>'
			. '<form method="post" action="' . esc_url( self::ask_url( $to ) ) . '">' . wp_nonce_field( self::NONCE, '_wpnonce', false, false )
			. '<label for="rl-signin-email">' . esc_html__( 'E-mail address', 'rooster-lms' ) . '</label><input type="email" id="rl-signin-email" name="' . esc_attr( self::EMAIL ) . '" required autocomplete="email" style="width:100%;padding:8px;margin:0 0 12px;box-sizing:border-box" />'
			. '<button type="submit" class="rl-rsvp__btn">' . esc_html__( 'E-mail me a sign-in link', 'rooster-lms' ) . '</button></form>'
			. '<p class="rl-rsvp__hint"><a href="' . esc_url( \RoosterLMS\Account\AccountUrls::login_url( self::destination( $to ) ) ) . '">' . esc_html__( 'Log in with a password instead', 'rooster-lms' ) . '</a></p>';
	}

	private static function page( string $body, string $referrer = 'no-referrer' ): void {
		header( 'Content-Type: text/html; charset=utf-8' );
		RsvpPage::output( $body, $referrer );
		exit;
	}

	private static function staff( int $user_id ): bool {
		return $user_id <= 0 || user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'edit_others_posts' ) || user_can( $user_id, 'list_users' );
	}

	private static function sign( int $user_id, int $expires, string $random, string $to ): string {
		$user = get_userdata( $user_id );
		$pass = $user instanceof \WP_User ? substr( (string) $user->user_pass, -16 ) : '';
		return substr( hash_hmac( 'sha256', 'signin|' . $user_id . '|' . $expires . '|' . $random . '|' . $to . '|' . $pass, wp_salt( 'auth' ) ), 0, 32 );
	}
}
