<?php

namespace RoosterLMS\Consent;

use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Suppressions {

	private static array $leaving = array();

	public static function hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	public static function add_hash( string $email_hash, SuppressionSource $source ): void {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $email_hash ) ) {
			return;
		}
		Db::query( 'INSERT IGNORE INTO %i (email_hash, source, created_at) VALUES (%s, %d, %s)', Db::table( 'suppressions' ), $email_hash, $source->value, Clock::now() );
	}

	public static function add( string $email, SuppressionSource $source ): void {
		if ( '' !== trim( $email ) ) {
			self::add_hash( self::hash( $email ), $source );
		}
	}

	public static function has( string $email ): bool {
		if ( '' === trim( $email ) ) {
			return false;
		}
		return null !== Db::value( 'SELECT /* outside-tx */ 1 FROM %i WHERE email_hash = %s', Db::table( 'suppressions' ), self::hash( $email ) );
	}

	public static function remove( string $email ): void {
		if ( '' === trim( $email ) ) {
			return;
		}
		Db::query( 'DELETE FROM %i WHERE email_hash = %s', Db::table( 'suppressions' ), self::hash( $email ) );
	}

	public static function exists_sql( string|SqlPart $hash_sql ): SqlPart {
		global $wpdb;
		return SqlPart::of( 'EXISTS ( SELECT 1 FROM %i sp WHERE sp.email_hash = ', Db::table( 'suppressions' ) )->add( $hash_sql )->add( ' )' );
	}

	public static function before_erase( int $user_id ): bool {
		return self::keep_no( $user_id, SuppressionSource::ERASED );
	}

	public static function on_user_register( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User || ! self::has( (string) $user->user_email ) ) {
			return;
		}
		Services::people()->sync( (int) $user->ID );
		Services::consent()->set_offers( (int) $user->ID, false, ConsentSource::UNSUBSCRIBE, Actor::system() );
	}

	public static function on_delete_user( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		self::keep_no( (int) $user->ID, SuppressionSource::DELETED );
		self::$leaving[ (int) $user->ID ] = (string) $user->user_email;
	}

	public static function on_deleted_user( $user_id ): void {
		$user_id = (int) $user_id;
		$email   = self::$leaving[ $user_id ] ?? '';
		unset( self::$leaving[ $user_id ] );
		if ( '' !== $email && false === get_userdata( $user_id ) ) {
			self::fire( $user_id, $email, 'deleted' );
		}
	}

	public static function on_removed_from_blog( $user_id, $blog_id = 0 ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User || get_current_blog_id() !== (int) $blog_id ) {
			return;
		}
		self::keep_no( (int) $user->ID, SuppressionSource::DELETED );
		self::fire( (int) $user->ID, (string) $user->user_email, 'removed' );
	}

	public static function fire( int $user_id, string $email, string $why ): void {
		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return;
		}
		$hash = self::hash( $email );
		Transaction::after_commit(
			static function () use ( $user_id, $email, $hash, $why ): void {
				do_action( 'rooster_lms_person_erased', $user_id, $email, $hash, $why );
			}
		);
	}

	private static function keep_no( int $user_id, SuppressionSource $source ): bool {
		$user = get_userdata( $user_id );
		if ( $user instanceof \WP_User && OffersConsent::NO === Services::consent()->of( $user_id )['offers'] ) {
			self::add( (string) $user->user_email, $source );
			return true;
		}
		return false;
	}

	public static function forget(): void {
		self::$leaving = array();
	}
}
