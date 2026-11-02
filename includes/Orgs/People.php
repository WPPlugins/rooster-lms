<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Consent\Suppressions;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Fold;
use RoosterLMS\I18n\Language;

defined( 'ABSPATH' ) || exit;

final class People {

	public const CHUNK = 1000;

	private static bool $registered = false;

	private static array $inserting = array();

	public function sync( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$key = Fold::name_key( $user );
		Db::query(

				'INSERT INTO %i (user_id, lang, name_key, updated_at) VALUES (%d, %s, %s, %s)
				ON DUPLICATE KEY UPDATE lang = VALUES(lang), name_key = VALUES(name_key), updated_at = VALUES(updated_at)',
				Db::table( 'people' ),
				$user_id,
				self::lang( $user ),
				$key,
				Transaction::now()

		);
		self::copy_key( $user_id, $key );
	}

	private static function copy_key( int $user_id, string $key ): void {
		Db::query( 'UPDATE %i SET name_key = %s WHERE user_id = %d AND name_key <> %s', Db::table( 'org_members' ), $key, $user_id, $key );
	}

	public static function repair_member_keys( int $org_id = 0, float $seconds = 0.0 ): array {
		global $wpdb;
		$until = $seconds > 0 ? microtime( true ) + $seconds : 0.0;
		$rows  = 0;
		$after = array( $org_id > 0 ? $org_id : 0, 0 );
		while ( true ) {
			$keys = Db::rows( SqlPart::of( 'SELECT org_id, user_id FROM %i WHERE ( org_id, user_id ) > ( %d, %d )', Db::table( 'org_members' ), $after[0], $after[1] )->add( $org_id > 0 ? SqlPart::of( ' AND org_id = %d', $org_id ) : SqlPart::of( '' ) )->add( SqlPart::of( ' ORDER BY org_id, user_id LIMIT %d /* outside-tx */', self::CHUNK ) ) );
			if ( array() === $keys ) {
				return array(
					'rows' => $rows,
					'done' => true,
				);
			}
			$first = $keys[0];
			$last  = end( $keys );
			$rows += Db::query( 'UPDATE %i m LEFT JOIN %i p ON p.user_id = m.user_id SET m.name_key = COALESCE(p.name_key, %s) WHERE ( m.org_id, m.user_id ) >= ( %d, %d ) AND ( m.org_id, m.user_id ) <= ( %d, %d ) AND m.name_key <> COALESCE(p.name_key, %s)', Db::table( 'org_members' ), Db::table( 'people' ), '', (int) $first['org_id'], (int) $first['user_id'], (int) $last['org_id'], (int) $last['user_id'], '' );
			$after = array( (int) $last['org_id'], (int) $last['user_id'] );
			if ( count( $keys ) < self::CHUNK ) {
				return array(
					'rows' => $rows,
					'done' => true,
				);
			}
			if ( $until > 0 && microtime( true ) >= $until ) {
				return array(
					'rows' => $rows,
					'done' => false,
				);
			}
		}
	}

	public function record_registration( int $user_id, string $phone, ?string $privacy_at, int $privacy_page, ?string $terms_at, int $terms_page ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		global $wpdb;
		$time = static fn( ?string $at ): ?string => null !== $at && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at ) ? $at : null;
		$set = SqlPart::of( 'phone = %s, updated_at = %s', mb_substr( trim( sanitize_text_field( $phone ) ), 0, 40 ), Transaction::now() );
		foreach ( array(
			'privacy' => array( $time( $privacy_at ), $privacy_page ),
			'terms'   => array( $time( $terms_at ), $terms_page ),
		) as $kind => $consent ) {
			$set = $set->add( null === $consent[0]
				? SqlPart::of( ', %i = NULL, %i = NULL', $kind . '_accepted_at', $kind . '_page_id' )
				: ( $consent[1] > 0
					? SqlPart::of( ', %i = %s, %i = %d', $kind . '_accepted_at', $consent[0], $kind . '_page_id', $consent[1] )
					: SqlPart::of( ', %i = %s, %i = NULL', $kind . '_accepted_at', $consent[0], $kind . '_page_id' ) ) );
		}
		Db::query( SqlPart::of( 'UPDATE %i SET ', Db::table( 'people' ) )->add( $set )->add( SqlPart::of( ' WHERE user_id = %d', $user_id ) ) );
	}

	public function registration( int $user_id ): ?array {
		$row = Db::row( 'SELECT phone, privacy_accepted_at, privacy_page_id, terms_accepted_at, terms_page_id FROM %i WHERE user_id = %d /* outside-tx */', Db::table( 'people' ), $user_id );
		if ( null === $row ) {
			return null;
		}
		return array(
			'phone'               => (string) $row['phone'],
			'privacy_accepted_at' => null === $row['privacy_accepted_at'] ? null : (string) $row['privacy_accepted_at'],
			'privacy_page_id'     => (int) $row['privacy_page_id'],
			'terms_accepted_at'   => null === $row['terms_accepted_at'] ? null : (string) $row['terms_accepted_at'],
			'terms_page_id'       => (int) $row['terms_page_id'],
		);
	}

	public function lock( int $user_id ): void {
		$name = 'people:' . $user_id;
		if ( 'X' === Transaction::lock_mode( $name ) ) {
			return;
		}
		Transaction::note_lock( $name, 'X' );
		Db::query(

				"INSERT INTO %i (user_id, lang, name_key, updated_at) VALUES (%d, '', '', %s) ON DUPLICATE KEY UPDATE user_id = user_id",
				Db::table( 'people' ),
				$user_id,
				Transaction::now()

		);
	}

	public function lock_many( array $user_ids ): void {
		$ids = array();
		foreach ( $user_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && 'X' !== Transaction::lock_mode( 'people:' . $id ) ) {
				$ids[ $id ] = $id;
			}
		}
		if ( array() === $ids ) {
			return;
		}
		ksort( $ids );
		global $wpdb;
		$now    = Transaction::now();
		$values = array();
		foreach ( $ids as $id ) {
			Transaction::note_lock( 'people:' . $id, 'X' );
			$values[] = SqlPart::of( "(%d, '', '', %s)", $id, $now );
		}
		Db::query( SqlPart::of( 'INSERT INTO %i (user_id, lang, name_key, updated_at) VALUES ', Db::table( 'people' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE user_id = user_id' ) );
	}

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 10, 1 );
		add_filter( 'wp_pre_insert_user_data', array( self::class, 'on_pre_insert_user' ), 10, 4 );
		add_action( 'user_register', array( self::class, 'on_user_written' ), 1, 1 );
		add_action( 'profile_update', array( self::class, 'on_user_written' ), 1, 1 );
		add_action( 'added_user_meta', array( $this, 'on_name_meta' ), 10, 3 );
		add_action( 'updated_user_meta', array( $this, 'on_name_meta' ), 10, 3 );
		add_action( 'deleted_user_meta', array( $this, 'on_name_meta' ), 10, 3 );
		add_action( 'deleted_user', array( $this, 'on_deleted_user' ), 10, 1 );
		add_action( 'remove_user_from_blog', array( $this, 'on_removed_from_blog' ), 10, 2 );
		add_action( 'switch_blog', array( self::class, 'on_switch_blog' ), 10, 2 );
		add_action( 'profile_update', array( VerifiedEmail::class, 'on_profile_update' ), 11, 2 );
		add_action( 'woocommerce_customer_email_verified', array( VerifiedEmail::class, 'on_woocommerce_verified' ), 3, 1 );
		add_action( 'user_register', array( Suppressions::class, 'on_user_register' ), 5, 1 );
		add_action( 'delete_user', array( Suppressions::class, 'on_delete_user' ), 10, 1 );
		add_action( 'deleted_user', array( Suppressions::class, 'on_deleted_user' ), 30, 1 );
		add_action( 'remove_user_from_blog', array( Suppressions::class, 'on_removed_from_blog' ), 5, 2 );
	}

	public static function on_switch_blog( $new_blog_id = 0, $prev_blog_id = 0 ): void {
		if ( (int) $new_blog_id === (int) $prev_blog_id ) {
			return;
		}
		Services::reset();
		OrgScope::forget();
		\RoosterLMS\Routing\Urls::reset();
	}

	public function on_profile_update( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$key = Fold::name_key( $user );
		Db::query(

				'UPDATE %i pe LEFT JOIN %i m ON m.user_id = pe.user_id SET pe.lang = %s, pe.name_key = %s, pe.updated_at = %s, m.name_key = %s WHERE pe.user_id = %d',
				Db::table( 'people' ),
				Db::table( 'org_members' ),
				self::lang( $user ),
				$key,
				Transaction::now(),
				$key,
				(int) $user->ID

		);
	}

	public static function on_pre_insert_user( $data, $update = false, $user_id = null, $userdata = array() ) {
		unset( $update, $userdata );
		self::$inserting[ (int) $user_id ] = true;
		return $data;
	}

	public static function on_user_written( $user_id ): void {
		unset( self::$inserting[ (int) $user_id ], self::$inserting[0] );
	}

	public function on_name_meta( $meta_id, $user_id, $meta_key ): void {
		unset( $meta_id );
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! in_array( (string) $meta_key, array( 'first_name', 'last_name', 'nickname' ), true ) || isset( self::$inserting[ $user_id ] ) || isset( self::$inserting[0] ) ) {
			return;
		}
		clean_user_cache( $user_id );
		$this->on_profile_update( $user_id );
	}

	public function on_deleted_user( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			$this->offboard_and_forget( $user_id );
		}
	}

	public function on_removed_from_blog( $user_id, $blog_id = 0 ): void {
		$user_id = (int) $user_id;
		if ( $user_id > 0 && get_current_blog_id() === (int) $blog_id ) {
			$this->offboard_and_forget( $user_id );
		}
	}

	private function offboard_and_forget( int $user_id ): void {
		Transaction::run(
			static function () use ( $user_id ): void {
			Services::members()->offboard( $user_id, Actor::system() );
				self::copy_key( $user_id, '' );
				Db::query( "UPDATE %i SET lang = '', name_key = '', time_factor = 100, notify_offers = IF( notify_offers = 2, 2, 0 ), notify_offers_at = NULL, notify_offers_src = 0, notify_service = 0, phone = '', privacy_accepted_at = NULL, privacy_page_id = NULL, terms_accepted_at = NULL, terms_page_id = NULL, email_verified = '', email_changed_at = NULL, updated_at = %s WHERE user_id = %d", Db::table( 'people' ), Transaction::now(), $user_id );
				Services::notifier()->delete_user( $user_id );
				Services::archive()->delete_user( $user_id );
			}
		);
	}

	private static function lang( \WP_User $user ): string {
		$locale = (string) $user->locale;
		return '' === $locale ? '' : Language::normalize( $locale );
	}
}
