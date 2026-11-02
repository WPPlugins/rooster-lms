<?php

namespace RoosterLMS\Earlier;

use RoosterLMS\Consent\ConsentService;
use RoosterLMS\Consent\OffersConsent;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\UI\Kses;

defined( 'ABSPATH' ) || exit;

final class Unsubscribe {

	public const ARG = 'rl_unsubscribe';

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
	}

	public static function url( int $user_id ): string {
		return add_query_arg( self::ARG, rawurlencode( ConsentService::unsubscribe_token( $user_id ) ), home_url( '/' ) );
	}

	public static function headers( int $user_id ): array {
		return array(
			'List-Unsubscribe: <' . esc_url_raw( self::url( $user_id ) ) . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
		);
	}

	public static function resolve( string $token, bool $post ): array {
		$user_id = ConsentService::user_of_token( $token );
		if ( $user_id <= 0 ) {
			return array(
				'status'  => 404,
				'state'   => 'invalid',
				'user_id' => 0,
			);
		}
		if ( $post ) {
			Services::consent()->unsubscribe( $token );
			return array(
				'status'  => 200,
				'state'   => 'done',
				'user_id' => $user_id,
			);
		}
		return array(
			'status'  => 200,
			'state'   => OffersConsent::NO === Services::consent()->of( $user_id )['offers'] ? 'stopped' : 'confirm',
			'user_id' => $user_id,
		);
	}

	public function serve(): void {
		$token = Links::token_arg( self::ARG );
		if ( '' === $token ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$answer = self::resolve( $token, 'POST' === $method );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		wp_die( wp_kses( self::page( $answer['state'], $token ), Kses::front() ), esc_html( self::title( $answer['state'] ) ), array( 'response' => (int) $answer['status'] ) );
	}

	public static function title( string $state ): string {
		return 'invalid' === $state ? __( 'This link does not work', 'rooster-lms' ) : __( 'E-mails about new lessons', 'rooster-lms' );
	}

	public static function page( string $state, string $token ): string {
		$html = '<h1>' . esc_html( self::title( $state ) ) . '</h1>';
		switch ( $state ) {
			case 'invalid':
				return $html . '<p>' . esc_html__( 'The link may be incomplete. Copy the whole link from the e-mail, or change your notification settings in your account.', 'rooster-lms' ) . '</p>';
			case 'confirm':
				return $html . '<p>' . esc_html__( 'Do you want to stop the e-mails about new lessons and courses related to the ones you attended? E-mails about lessons you booked (reminders, changes) are not affected.', 'rooster-lms' ) . '</p>'
					. '<form method="post" action="' . esc_url( add_query_arg( self::ARG, rawurlencode( $token ), home_url( '/' ) ) ) . '"><input type="hidden" name="List-Unsubscribe" value="One-Click" />'
					. '<p><button type="submit" class="button button-primary">' . esc_html__( 'Stop these e-mails', 'rooster-lms' ) . '</button></p></form>';
			default:
				return $html . '<p>' . esc_html__( 'Done: you will not get e-mails about new related lessons any more. You can switch them on again in your account\'s notification settings.', 'rooster-lms' ) . '</p>';
		}
	}
}
