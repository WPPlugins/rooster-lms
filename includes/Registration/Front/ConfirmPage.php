<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class ConfirmPage {

	public const ARG = 'rl_reg_confirm';

	public const ERROR_ARG = 'rl_reg_error';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
	}

	public static function url( string $token, string $error = '' ): string {
		$url = add_query_arg( self::ARG, rawurlencode( $token ), home_url( '/' ) );
		return '' !== $error ? add_query_arg( self::ERROR_ARG, rawurlencode( $error ), $url ) : $url;
	}

	public static function state( string $token ): string {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $token ) ) {
			return 'invalid';
		}
		$pending = Services::registration_pending()->find( $token );
		if ( null === $pending ) {
			return 'invalid';
		}
		return '' !== (string) ( $pending['payload']['password_hash'] ?? '' ) ? 'password' : 'confirm';
	}

	public static function serve(): void {
		$token = Links::token_arg( self::ARG );
		if ( '' === $token ) {
			return;
		}
		$state = self::state( $token );
		if ( 'invalid' === $state ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( Urls::outcome_url( 'expired' ) ) );
			Urls::halt();
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		$error = 'password' === \RoosterLMS\Blocks\Request::key( self::ERROR_ARG );
		wp_die( wp_kses( self::page( $state, $token, $error ), Kses::front() ), esc_html__( 'Confirm your account', 'rooster-lms' ), array( 'response' => 200 ) );
	}

	public static function page( string $state, string $token, bool $error = false ): string {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$html = '<h1>' . esc_html__( 'Confirm your account', 'rooster-lms' ) . '</h1>'
			/* translators: %s: site name. */
			. '<p>' . esc_html( sprintf( __( 'Someone asked for an account on %s with this e-mail address. If it was you, confirm below. If it was not, close this page: nothing is created.', 'rooster-lms' ), $site ) ) . '</p>'
			. '<form method="post" action="' . esc_url( rest_url( 'rooster-lms/v1/register/confirm/' . $token ) ) . '">';
		if ( 'password' === $state ) {
			if ( $error ) {
				$html .= '<p class="rooster-lms-error" role="alert"><strong>' . esc_html__( 'That is not the password you chose. Try again, or get a link to set a new one.', 'rooster-lms' ) . '</strong></p>';
			}
			$html .= '<p><label for="rl-reg-confirm-password">' . esc_html__( 'The password you chose when you registered', 'rooster-lms' ) . '</label><br />'
				. '<input type="password" id="rl-reg-confirm-password" name="password" autocomplete="current-password" required /></p>'
				. '<p><button type="submit" class="button button-primary">' . esc_html__( 'Create my account', 'rooster-lms' ) . '</button></p>'
				. '</form><form method="post" action="' . esc_url( rest_url( 'rooster-lms/v1/register/confirm/' . $token ) ) . '">'
				. '<input type="hidden" name="reset" value="1" />'
				. '<p><button type="submit" class="button">' . esc_html__( 'I do not remember it: e-mail me a link to set a password', 'rooster-lms' ) . '</button></p>';
		} else {
			$html .= '<p><button type="submit" class="button button-primary">' . esc_html__( 'Create my account', 'rooster-lms' ) . '</button></p>';
		}
		return $html . '</form>';
	}
}
