<?php

namespace RoosterLMS\Points;

use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class SessionLimit {

	public static function register(): void {
		add_action( 'set_logged_in_cookie', array( self::class, 'on_login' ), 20, 6 );
	}

	public static function on_login( $cookie, $expire, $expiration, $user_id, $scheme = 'logged_in', $token = '' ): void {
		unset( $cookie, $expire, $expiration, $scheme );
		$limit   = (int) Settings::get( 'session_limit' );
		$user_id = (int) $user_id;
		if ( $limit <= 0 || $user_id <= 0 || ! is_string( $token ) || '' === $token || user_can( $user_id, 'manage_options' ) ) {
			return;
		}
		self::enforce( $user_id, $limit, $token );
	}

	public static function enforce( int $user_id, int $limit, string $keep_token = '' ): int {
		if ( 'WP_User_Meta_Session_Tokens' !== apply_filters( 'session_token_manager', 'WP_User_Meta_Session_Tokens' ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter, read only.
			return 0;
		}
		return SessionTokens::for_user( $user_id )->keep_newest( max( 1, $limit ), '' === $keep_token ? '' : hash( 'sha256', $keep_token ) );
	}
}
