<?php

namespace RoosterLMS\Commerce\WooCommerce;

use RoosterLMS\Admin\Request;
use RoosterLMS\Core\Clock;
use RoosterLMS\Invitations\RsvpPage;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Orgs\VerifiedEmail;
use RoosterLMS\Registration\Front\Mails;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class GuestClaim {

	public const ARG = 'rl_claim';

	public const LINK_DAYS = 7;

	public const LIMIT = 50;

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'user_register', array( self::class, 'on_account' ), 20, 1 );
		add_action( 'wp_login', array( self::class, 'on_login' ), 20, 2 );
		add_action( 'woocommerce_customer_email_verified', array( self::class, 'on_account' ), 4, 1 );
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
	}

	public static function on_login( $login, $user = null ): void {
		unset( $login );
		if ( $user instanceof \WP_User ) {
			self::on_account( (int) $user->ID );
		}
	}

	public static function on_account( $user_id ): int {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User || '' === (string) $user->user_email || ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$orders = self::claimable( $user );
		if ( array() === $orders ) {
			return 0;
		}
		if ( VerifiedEmail::is_verified( (int) $user->ID ) ) {
			return self::attach( $user, $orders );
		}
		self::send_claim( $user );
		return 0;
	}

	public static function attach_verified( int $user_id ): int {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! function_exists( 'wc_get_orders' ) || ! VerifiedEmail::is_verified( $user_id ) ) {
			return 0;
		}
		return self::attach( $user, self::claimable( $user ) );
	}

	public static function token( int $user_id, int $expires = 0 ): string {
		$user    = get_userdata( $user_id );
		$expires = $expires > 0 ? $expires : Clock::timestamp() + self::LINK_DAYS * DAY_IN_SECONDS;
		$address = $user instanceof \WP_User ? VerifiedEmail::hash( (string) $user->user_email ) : '';
		return $user_id . '.' . $expires . '.' . substr( hash_hmac( 'sha256', 'claim|' . $user_id . '|' . $address . '|' . $expires, wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function user_of( string $token ): int {
		if ( 1 !== preg_match( '/^(\d{1,20})\.(\d{1,12})\.([0-9a-f]{32})$/', $token, $m ) ) {
			return 0;
		}
		$user_id = (int) $m[1];
		$expires = (int) $m[2];
		if ( $user_id <= 0 || $expires < Clock::timestamp() || ! get_userdata( $user_id ) instanceof \WP_User ) {
			return 0;
		}
		return hash_equals( self::token( $user_id, $expires ), $token ) ? $user_id : 0;
	}

	public static function url( string $token ): string {
		return add_query_arg( self::ARG, rawurlencode( $token ), home_url( '/' ) );
	}

	public static function resolve( string $token, bool $post ): array {
		$user_id = self::user_of( $token );
		if ( $user_id <= 0 ) {
			return array(
				'status'   => 404,
				'state'    => 'invalid',
				'attached' => 0,
			);
		}
		if ( ! $post ) {
			return array(
				'status'   => 200,
				'state'    => 'confirm',
				'attached' => 0,
			);
		}
		VerifiedEmail::mark( $user_id );
		return array(
			'status'   => 200,
			'state'    => 'done',
			'attached' => self::attach_verified( $user_id ),
		);
	}

	public static function nonce_action( string $token ): string {
		return 'rooster_lms_claim_' . $token;
	}

	public static function serve(): void {
		$token = Links::token_arg( self::ARG );
		if ( '' === $token ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$answer = self::resolve( $token, 'POST' === $method && Request::posted_nonce_valid( RsvpPage::NONCE_FIELD, self::nonce_action( $token ) ) );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		wp_die( wp_kses( self::page( $answer['state'], $token, $answer['attached'] ), Kses::front() ), esc_html__( 'Your earlier orders', 'rooster-lms' ), array( 'response' => (int) $answer['status'] ) );
	}

	public static function page( string $state, string $token, int $attached = 0 ): string {
		$html = '<h1>' . esc_html__( 'Your earlier orders', 'rooster-lms' ) . '</h1>';
		switch ( $state ) {
			case 'invalid':
				return $html . '<p>' . esc_html__( 'This link does not work (it may be incomplete or expired). Log in to get a new one.', 'rooster-lms' ) . '</p>';
			case 'confirm':
				return $html . '<p>' . esc_html__( 'Add the orders placed with this e-mail address, and the courses they paid for, to your account?', 'rooster-lms' ) . '</p>'
					. '<form method="post" action="' . esc_url( self::url( $token ) ) . '">' . RsvpPage::nonce_input( self::nonce_action( $token ) ) . '<p><button type="submit" class="button button-primary">' . esc_html__( 'Add my orders to my account', 'rooster-lms' ) . '</button></p></form>';
			default:
				return $html . '<p>' . esc_html(
					/* translators: %d: number of orders. */
					sprintf( _n( 'Done: %d order was added to your account.', 'Done: %d orders were added to your account.', $attached, 'rooster-lms' ), $attached )
				) . '</p><p><a href="' . esc_url( \RoosterLMS\Account\AccountUrls::login_url() ) . '">' . esc_html__( 'Log in', 'rooster-lms' ) . '</a></p>';
		}
	}

	private static function claimable( \WP_User $user ): array {
		$orders  = wc_get_orders(
			array(
				'customer_id'   => 0,
				'billing_email' => (string) $user->user_email,
				'status'        => array_map( static fn( string $s ): string => 'wc-' . $s, array_merge( Granting::paid_statuses(), array( 'on-hold', 'pending' ) ) ),
				'type'          => 'shop_order',
				'limit'         => self::LIMIT,
				'return'        => 'objects',
			)
		);
		$changed = VerifiedEmail::changed_at( (int) $user->ID );
		$since   = '' !== $changed ? (int) strtotime( $changed . ' UTC' ) : 0;
		$out     = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( ! $order instanceof \WC_Order || (int) $order->get_customer_id() > 0 || 0 !== strcasecmp( (string) $order->get_billing_email(), (string) $user->user_email ) || ! Lines::has_rooster_lines( $order ) ) {
				continue;
			}
			$created = $order->get_date_created();
			if ( $since > 0 && ( null === $created || $created->getTimestamp() < $since ) ) {
				continue;
			}
			$out[] = $order;
		}
		return $out;
	}

	private static function attach( \WP_User $user, array $orders ): int {
		$n = 0;
		foreach ( $orders as $order ) {
			if ( (int) $order->get_customer_id() > 0 ) {
				continue;
			}
			$order->set_customer_id( (int) $user->ID );
			$order->save();
			$order->add_order_note( __( 'Rooster LMS: attached to the customer account with the billing e-mail (the address was confirmed).', 'rooster-lms' ) );
			++$n;
			if ( Granting::is_paid( $order ) ) {
				Granting::grant_order( $order );
			}
		}
		return $n;
	}

	private static function send_claim( \WP_User $user ): void {
		$key = 'rooster_lms_claim_' . (int) $user->ID . '_' . substr( VerifiedEmail::hash( (string) $user->user_email ), 0, 12 );
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		Mails::guest_orders_claim( $user, self::url( self::token( (int) $user->ID ) ), self::LINK_DAYS );
	}
}
