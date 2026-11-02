<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class VerifiedEmail {

	public static function hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	public static function mark( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || '' === (string) $user->user_email ) {
			return;
		}
		Services::people()->sync( $user_id );
		Db::query( 'UPDATE %i SET email_verified = %s WHERE user_id = %d', Db::table( 'people' ), self::hash( (string) $user->user_email ), $user_id );
	}

	public static function is_verified( int $user_id ): bool {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User || '' === (string) $user->user_email ) {
			return false;
		}
		$stored = (string) Db::value( 'SELECT /* outside-tx */ email_verified FROM %i WHERE user_id = %d', Db::table( 'people' ), $user_id );
		if ( '' !== $stored && hash_equals( $stored, self::hash( (string) $user->user_email ) ) ) {
			return true;
		}
		return self::woocommerce_verified( $user_id );
	}

	public static function changed_at( int $user_id ): string {
		return (string) Db::value( 'SELECT /* outside-tx */ email_changed_at FROM %i WHERE user_id = %d', Db::table( 'people' ), $user_id );
	}

	public static function on_profile_update( $user_id, $old_user = null ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User || ! $old_user instanceof \WP_User || 0 === strcasecmp( trim( (string) $old_user->user_email ), trim( (string) $user->user_email ) ) ) {
			return;
		}
		Services::people()->sync( (int) $user->ID );
		Db::query( 'UPDATE %i SET email_changed_at = %s WHERE user_id = %d', Db::table( 'people' ), Clock::now(), (int) $user->ID );
		\RoosterLMS\Consent\Suppressions::on_user_register( (int) $user->ID );
	}

	public static function on_woocommerce_verified( $user_id ): void {
		self::mark( (int) $user_id );
	}

	public static function woocommerce_verified( int $user_id ): bool {
		$class = 'Automattic\\WooCommerce\\Internal\\CustomerEmailVerification\\EmailVerificationService';
		if ( ! function_exists( 'wc_get_container' ) || ! class_exists( $class ) ) {
			return false;
		}
		try {
			$service = wc_get_container()->get( $class );
			return is_object( $service ) && method_exists( $service, 'is_verified' ) && true === $service->is_verified( $user_id );
		} catch ( \Throwable $e ) {
			unset( $e );
			return false;
		}
	}
}
