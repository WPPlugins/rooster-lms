<?php

namespace RoosterLMS\Live\MaterialQr;

use RoosterLMS\Invitations\RsvpPage;

defined( 'ABSPATH' ) || exit;

final class MaterialQrRoute {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'init', array( self::class, 'add_rewrite_rules' ), 4 );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'parse_request', array( self::class, 'parse_request' ), 0 );
	}

	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^' . MaterialQrService::BASE . '/([' . MaterialQrService::CODE_CHARS . ']{' . MaterialQrService::CODE_LENGTH . '})/?$', 'index.php?' . MaterialQrService::QUERY_VAR . '=$matches[1]', 'top' );
	}

	public static function query_vars( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = MaterialQrService::QUERY_VAR;
		}
		return $vars;
	}

	public static function parse_request( $wp ): void {
		$vars = $wp instanceof \WP && is_array( $wp->query_vars ) ? $wp->query_vars : array();
		$code = isset( $vars[ MaterialQrService::QUERY_VAR ] ) && is_string( $vars[ MaterialQrService::QUERY_VAR ] ) ? $vars[ MaterialQrService::QUERY_VAR ] : '';
		if ( '' === $code ) {
			return;
		}
		$accept = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';
		$answer = self::answer( $code, get_current_user_id(), $accept );
		foreach ( RsvpPage::HEADERS as $name => $value ) {
			header( $name . ': ' . $value );
		}
		nocache_headers();
		if ( '' !== $answer['redirect'] ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $answer['redirect'] ), 302, 'Rooster LMS' );
			exit;
		}
		status_header( $answer['status'] );
		header( 'Content-Type: text/html; charset=utf-8' );
		RsvpPage::output( $answer['html'] );
		exit;
	}

	public static function answer( string $code, int $user_id, string $accept ): array {
		$scan = ( new MaterialQrService() )->scan( $code, $user_id, $accept );
		if ( 'ok' === $scan['state'] ) {
			return array(
				'status'   => 302,
				'redirect' => $scan['url'],
				'html'     => '',
			);
		}
		if ( 'guest' === $scan['state'] ) {
			$here = MaterialQrService::url( $code );
			return array(
				'status'   => 200,
				'redirect' => '',
				'html'     => '<h1>' . esc_html__( 'Open the material', 'rooster-lms' ) . '</h1><p>' . esc_html__( 'Sign in to see the material of this event. Attendees who sign in during the session are also marked present.', 'rooster-lms' ) . '</p>'
					. '<p><a class="rl-rsvp__btn" href="' . esc_url( \RoosterLMS\Account\AccountUrls::login_url( $here ) ) . '">' . esc_html__( 'Log in', 'rooster-lms' ) . '</a> '
					. '<a class="rl-rsvp__btn rl-rsvp__btn--maybe" href="' . esc_url( SignInLink::ask_url( 'm.' . $code ) ) . '">' . esc_html__( 'E-mail me a sign-in link', 'rooster-lms' ) . '</a></p>'
					. '<p class="rl-rsvp__hint"><a href="' . esc_url( $scan['url'] ) . '">' . esc_html__( 'Continue without signing in', 'rooster-lms' ) . '</a></p>',
			);
		}
		return array(
			'status'   => 404,
			'redirect' => '',
			'html'     => '<h1>' . esc_html__( 'This material is not available', 'rooster-lms' ) . '</h1><p>' . esc_html__( 'The code may have been switched off. Ask the organiser for the material.', 'rooster-lms' ) . '</p>',
		);
	}
}
