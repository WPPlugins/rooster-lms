<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\Data\SqlPart;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\Ledger;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Notify\BrandedRenderer;

defined( 'ABSPATH' ) || exit;

final class Claim {

	public const TYPE = 'claim';

	private static array $sent = array();

	private static ?bool $any = null;

	public static function register(): void {
		add_filter( 'rooster_lms_own_mail', array( self::class, 'mail' ), 20 );
		add_action( 'rooster_lms_notification_sent', array( self::class, 'sent' ), 10, 3 );
		add_action( 'after_password_reset', array( self::class, 'claimed' ), 10, 1 );
		add_action( 'wp_login', array( self::class, 'logged_in' ), 10, 2 );
	}

	public static function flag( int $user_id, int $run_id ): void {
		self::ledger()->put( self::TYPE, (string) $user_id, ImportObject::USER, $user_id, '', LedgerMode::COPIED, null, $run_id );
		self::$any = true;
	}

	private static function any(): bool {
		if ( null === self::$any ) {
			global $wpdb;
			self::$any = null !== \RoosterLMS\Data\Db::value( SqlPart::of( 'SELECT source_key FROM %i WHERE source_lms = %s AND source_type = %s LIMIT 1', \RoosterLMS\Data\Db::table( 'import_map' ), AmeliaSource::ID, self::TYPE ) );
		}
		return self::$any;
	}

	public static function forget(): void {
		self::$any  = null;
		self::$sent = array();
	}

	public static function pending( int $user_id ): bool {
		return $user_id > 0 && array() !== self::ledger()->get_many( self::TYPE, array( (string) $user_id ) );
	}

	public static function clear( int $user_id ): void {
		global $wpdb;
		\RoosterLMS\Data\Db::query( SqlPart::of( 'DELETE FROM %i WHERE source_lms = %s AND source_type = %s AND source_key = %s', \RoosterLMS\Data\Db::table( 'import_map' ), AmeliaSource::ID, self::TYPE, (string) $user_id ) );
	}

	public static function link( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return '';
		}
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return '';
		}
		return network_site_url( 'wp-login.php?action=rp&key=' . rawurlencode( $key ) . '&login=' . rawurlencode( $user->user_login ), 'login' );
	}

	public static function mail( $atts ) {
		if ( ! is_array( $atts ) || ! is_string( $atts['message'] ?? null ) || ! str_contains( $atts['message'], BrandedRenderer::MARKER ) || ! self::any() ) {
			return $atts;
		}
		$to = $atts['to'] ?? '';
		$to = is_array( $to ) ? ( 1 === count( $to ) ? (string) reset( $to ) : '' ) : (string) $to;
		if ( '' === $to || str_contains( $to, ',' ) ) {
			return $atts;
		}
		$user = get_user_by( 'email', trim( $to ) );
		if ( ! $user instanceof \WP_User || ! self::pending( (int) $user->ID ) ) {
			return $atts;
		}
		$lang = preg_match( '/<html lang="([^"]+)"/', $atts['message'], $m ) ? $m[1] : '';
		$html = (string) Switcher::with( $lang, static fn(): string => self::paragraph( (int) $user->ID, $lang ) );
		if ( '' === $html ) {
			return $atts;
		}
		$at = strrpos( $atts['message'], '</div></body>' );
		if ( false === $at ) {
			return $atts;
		}
		$atts['message']               = substr( $atts['message'], 0, $at ) . $html . substr( $atts['message'], $at );
		self::$sent[ (int) $user->ID ] = true;
		return $atts;
	}

	private static function paragraph( int $user_id, string $lang ): string {
		$link = self::link( $user_id );
		$lost = \RoosterLMS\Account\PasswordReset::lost_url();
		$html = '' === $link ? '' : '<div style="padding:16px 24px;font-size:14px;line-height:1.6;border-top:1px solid #eeeeee;">'
			. '<p style="margin:0 0 8px;">' . esc_html__( 'Your bookings now live in your account on this site. Set a password to open it:', 'rooster-lms' ) . '</p>'
			. '<p style="margin:0 0 8px;"><a href="' . esc_url( $link ) . '">' . esc_html__( 'Claim your account', 'rooster-lms' ) . '</a></p>'
			. '<p style="margin:0;color:#646970;font-size:12px;">' . esc_html__( 'If the link has expired, ask for a new one:', 'rooster-lms' ) . ' <a href="' . esc_url( $lost ) . '">' . esc_html__( 'Lost your password?', 'rooster-lms' ) . '</a></p>'
			. '</div>';
		$filtered = apply_filters( 'rooster_lms_amelia_claim_html', $html, $user_id, $lang );
		return is_string( $filtered ) ? $filtered : $html;
	}

	public static function sent( $notification_id, $key, $recipient_id ): void {
		unset( $notification_id, $key );
		$user = (int) $recipient_id;
		if ( isset( self::$sent[ $user ] ) ) {
			unset( self::$sent[ $user ] );
			self::clear( $user );
		}
	}

	public static function claimed( $user ): void {
		if ( $user instanceof \WP_User && self::pending( (int) $user->ID ) ) {
			self::clear( (int) $user->ID );
		}
	}

	public static function logged_in( $login, $user ): void {
		unset( $login );
		self::claimed( $user );
	}

	private static function ledger(): Ledger {
		return new Ledger( AmeliaSource::ID );
	}
}
