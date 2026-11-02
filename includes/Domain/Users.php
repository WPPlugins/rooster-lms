<?php

namespace RoosterLMS\Domain;

defined( 'ABSPATH' ) || exit;

final class Users {

	public static function get( int $user_id ): ?\WP_User {
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( get_current_user_id() === $user_id ) {
			return wp_get_current_user();
		}
		$user = get_userdata( $user_id );
		return $user instanceof \WP_User ? $user : null;
	}

	public static function can( int $user_id, string $cap, ...$args ): bool {
		$user = self::get( $user_id );
		if ( null === $user ) {
			return false;
		}
		return user_can( $user, $cap, ...$args );
	}
}
