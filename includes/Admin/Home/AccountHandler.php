<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Account\RoosterAccount;
use RoosterLMS\Account\Signup;
use RoosterLMS\Admin\AdminPost;
use RoosterLMS\Admin\Request;

defined( 'ABSPATH' ) || exit;

final class AccountHandler {

	public const CAP = 'manage_options';

	public static function register(): void {
		add_action( 'admin_post_' . TrialCard::CONNECT, array( self::class, 'connect' ) );
		add_action( 'admin_post_' . TrialCard::DISCONNECT, array( self::class, 'disconnect' ) );
		add_action( 'admin_post_' . TrialCard::REFRESH, array( self::class, 'refresh' ) );
		add_action( 'admin_post_' . TrialCard::SIGNUP, array( self::class, 'signup' ) );
		add_action( 'admin_post_' . TrialCard::SIGNUP_CHECK, array( self::class, 'signup_check' ) );
		add_action( 'admin_post_' . TrialCard::SIGNUP_CANCEL, array( self::class, 'signup_cancel' ) );
	}

	public static function signup(): void {
		AdminPost::verify( TrialCard::SIGNUP, self::CAP );
		$f    = Request::posted_array( 'rl_signup' );
		$text = static fn( string $k ): string => is_string( $f[ $k ] ?? null ) ? mb_substr( trim( (string) $f[ $k ] ), 0, 190 ) : '';
		self::back( 'signup_' . Signup::start( $text( 'email' ), $text( 'first_name' ), $text( 'surname' ), $text( 'company' ) ), Registry::PRO_ANCHOR );
	}

	public static function signup_check(): void {
		AdminPost::verify( TrialCard::SIGNUP_CHECK, self::CAP );
		$status = Signup::poll()['status'];
		self::back( 'signup_' . ( 'none' === $status ? 'expired' : $status ), 'connected' === $status ? StatusRows::ACCOUNT_ANCHOR : Registry::PRO_ANCHOR );
	}

	public static function signup_cancel(): void {
		AdminPost::verify( TrialCard::SIGNUP_CANCEL, self::CAP );
		Signup::cancel();
		self::back( 'signup_cancelled', Registry::PRO_ANCHOR );
	}

	public static function connect(): void {
		AdminPost::verify( TrialCard::CONNECT, self::CAP );
		$key    = Request::posted_ascii_in( 'rl_account', 'key' );
		$posted = Request::posted_array( 'rl_account' );
		$hub    = is_string( $posted['hub'] ?? null ) ? $posted['hub'] : '';
		self::back( 'account_' . RoosterAccount::connect( $key, $hub ) );
	}

	public static function disconnect(): void {
		AdminPost::verify( TrialCard::DISCONNECT, self::CAP );
		RoosterAccount::disconnect();
		self::back( 'account_disconnected' );
	}

	public static function refresh(): void {
		AdminPost::verify( TrialCard::REFRESH, self::CAP );
		self::back( null === RoosterAccount::refresh_wallet() ? 'account_unreachable' : 'account_refreshed' );
	}

	private static function back( string $key, string $anchor = StatusRows::ACCOUNT_ANCHOR ): void {
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( \RoosterLMS\Admin\Notices::url( HomePage::url(), $key ) . '#' . $anchor ) );
		exit;
	}
}
