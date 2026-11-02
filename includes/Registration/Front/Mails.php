<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Notify\MemberMailWrapper;
use RoosterLMS\Registration\PendingService;

defined( 'ABSPATH' ) || exit;

final class Mails {

	public static function confirm( string $email, string $token, string $first, string $lang ): bool {
		$url = Urls::confirm_url( $token );
		return (bool) Switcher::with(
			$lang,
			static function () use ( $email, $url, $first, $lang ): bool {
				$site = self::site();
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Confirm your registration at %s', 'rooster-lms' ), $site );
				$body    = self::hello( $first )
					/* translators: %s: site name. */
					. self::para( sprintf( __( 'Thank you for registering at %s. Confirm your e-mail address to create your account:', 'rooster-lms' ), $site ) )
					. self::button( $url, __( 'Confirm my registration', 'rooster-lms' ) )
					/* translators: %d: hours. */
					. self::para( sprintf( _n( 'The link works once, for %d hour.', 'The link works once, for %d hours.', PendingService::TTL_HOURS, 'rooster-lms' ), PendingService::TTL_HOURS ) )
					. self::para( __( 'If you did not register, ignore this message: no account is created.', 'rooster-lms' ), true );
				return self::send( $email, $subject, $body, $lang );
			}
		);
	}

	public static function existing( \WP_User $user ): bool {
		$lang = Services::notifier()->language_of( (int) $user->ID, 0 );
		return (bool) Switcher::with(
			$lang,
			static function () use ( $user, $lang ): bool {
				$site = self::site();
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Your account at %s', 'rooster-lms' ), $site );
				$body    = self::hello( (string) $user->first_name )
					/* translators: %s: site name. */
					. self::para( sprintf( __( 'Someone, probably you, tried to register at %s with this e-mail address. You already have an account, so no new one was created.', 'rooster-lms' ), $site ) )
					. self::button( wp_login_url(), __( 'Log in', 'rooster-lms' ) )
					. self::para( __( 'Forgot your password? Choose a new one here:', 'rooster-lms' ) . ' <a href="' . esc_url( wp_lostpassword_url() ) . '">' . esc_html__( 'Lost your password?', 'rooster-lms' ) . '</a>' )
					. self::para( __( 'If this was not you, ignore this message.', 'rooster-lms' ), true );
				return self::send( (string) $user->user_email, $subject, $body, $lang );
			}
		);
	}

	public static function set_password( \WP_User $user, string $lang ): bool {
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return false;
		}
		$url = network_site_url( 'wp-login.php?action=rp&key=' . rawurlencode( $key ) . '&login=' . rawurlencode( (string) $user->user_login ), 'login' );
		return (bool) Switcher::with(
			$lang,
			static function () use ( $user, $url, $lang ): bool {
				$site = self::site();
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Set your password at %s', 'rooster-lms' ), $site );
				$body    = self::hello( (string) $user->first_name )
					/* translators: %s: site name. */
					. self::para( sprintf( __( 'Your account at %s is ready. Choose your password to log in:', 'rooster-lms' ), $site ) )
					. self::button( $url, __( 'Set my password', 'rooster-lms' ) )
					/* translators: %s: the login name. */
					. self::para( sprintf( __( 'Your username: %s', 'rooster-lms' ), (string) $user->user_login ), true );
				return self::send( (string) $user->user_email, $subject, $body, $lang );
			}
		);
	}

	public static function guest_orders_claim( \WP_User $user, string $url, int $days ): bool {
		$lang = Services::notifier()->language_of( (int) $user->ID, 0 );
		return (bool) Switcher::with(
			$lang,
			static function () use ( $user, $url, $lang, $days ): bool {
				$site = self::site();
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Add your earlier orders to your account at %s', 'rooster-lms' ), $site );
				$body    = self::hello( (string) $user->first_name )
					/* translators: %s: site name. */
					. self::para( sprintf( __( 'An account at %s uses this e-mail address, and earlier orders were placed with it without an account. If the account is yours, confirm to add those orders, and the courses they paid for, to it:', 'rooster-lms' ), $site ) )
					. self::button( $url, __( 'Add my orders to my account', 'rooster-lms' ) )
					/* translators: %d: days. */
					. self::para( sprintf( _n( 'The link works for %d day.', 'The link works for %d days.', $days, 'rooster-lms' ), $days ) )
					. self::para( __( 'If you did not create this account, ignore this message: nothing changes.', 'rooster-lms' ), true );
				return self::send( (string) $user->user_email, $subject, $body, $lang );
			}
		);
	}

	private static function send( string $to, string $subject, string $body, string $lang ): bool {
		$html = Services::branded_renderer()->render( 0, $lang, $subject, $body );
		return (bool) MemberMailWrapper::own( static fn() => wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) ) );
	}

	private static function site(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	private static function hello( string $first ): string {
		/* translators: %s: the recipient's first name. */
		$text = '' !== trim( $first ) ? sprintf( __( 'Hello %s,', 'rooster-lms' ), trim( $first ) ) : __( 'Hello,', 'rooster-lms' );
		return '<h2 style="font-family:Arial,Helvetica,sans-serif;margin:0 0 16px;font-size:20px;color:#1d2327;">' . esc_html( $text ) . '</h2>';
	}

	private static function para( string $text, bool $small = false, bool $html = false ): string {
		$style = $small ? 'margin:16px 0 0;font-size:12px;color:#646970;' : 'margin:0 0 12px;';
		return '<p style="' . $style . '">' . ( $html ? $text : wp_kses( $text, array( 'a' => array( 'href' => array() ) ) ) ) . '</p>';
	}

	private static function button( string $url, string $label ): string {
		return '<p style="margin:16px 0 20px;"><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:10px 18px;border-radius:6px;background:#2a69b8;color:#ffffff;text-decoration:none;font-weight:600;">' . esc_html( $label ) . '</a></p>'
			. '<p style="margin:0 0 12px;font-size:12px;color:#646970;word-break:break-all;">' . esc_html( $url ) . '</p>';
	}
}
