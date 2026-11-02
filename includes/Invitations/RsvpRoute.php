<?php

namespace RoosterLMS\Invitations;

use RoosterLMS\Admin\Request;
use RoosterLMS\Live\Lesson\Links;

defined( 'ABSPATH' ) || exit;

final class RsvpRoute {

	public const VAR = 'rooster_lms_rsvp';

	public const DO_VAR = 'rooster_lms_rsvp_do';

	public const BASE = 'rooster-lms/rsvp';

	public const SECRET = 'rl_secret';

	public const ANSWER = 'rl_answer';

	public const STEP = 'rl_step';

	public static function nonce_action( string $token ): string {
		return 'rooster_lms_rsvp_' . $token;
	}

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
		add_rewrite_rule( '^' . self::BASE . '/([A-Za-z0-9_-]{43})(?:/(stop))?/?$', 'index.php?' . self::VAR . '=$matches[1]&' . self::DO_VAR . '=$matches[2]', 'top' );
	}

	public static function query_vars( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = self::VAR;
			$vars[] = self::DO_VAR;
		}
		return $vars;
	}

	public static function url( string $token, ?RsvpAnswer $answer = null ): string {
		$url = self::pretty() ? home_url( '/' . self::BASE . '/' . $token . '/' ) : add_query_arg( self::VAR, $token, home_url( '/' ) );
		return null === $answer || RsvpAnswer::NONE === $answer ? $url : add_query_arg( 'a', $answer->slug(), $url );
	}

	public static function stop_url( string $token ): string {
		return self::pretty() ? home_url( '/' . self::BASE . '/' . $token . '/stop/' ) : add_query_arg(
			array(
				self::VAR    => $token,
				self::DO_VAR => 'stop',
			),
			home_url( '/' )
		);
	}

	public static function parse_request( $wp ): void {
		$vars  = $wp instanceof \WP && is_array( $wp->query_vars ) ? $wp->query_vars : array();
		$token = isset( $vars[ self::VAR ] ) && is_string( $vars[ self::VAR ] ) ? $vars[ self::VAR ] : '';
		if ( '' === $token ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$stop   = 'stop' === ( $vars[ self::DO_VAR ] ?? '' );
		$arg    = static fn( string $key ): string => is_string( \RoosterLMS\UI\TableRequest::get( $key ) ) ? sanitize_key( (string) \RoosterLMS\UI\TableRequest::get( $key ) ) : '';
		$post     = 'POST' === $method;
		$verified = $post && ! $stop && Request::posted_nonce_valid( RsvpPage::NONCE_FIELD, self::nonce_action( $token ) );
		$response = self::handle( $token, $stop ? $post : $verified, $stop, $verified ? self::posted() : array(), RsvpAnswer::from_slug( $arg( 'a' ) ), $arg( 'rl_done' ) );
		self::emit( $response );
	}

	public static function posted(): array {
		return array(
			'secret'    => Request::posted_text( self::SECRET, 64 ),
			'answer'    => Request::posted_key( self::ANSWER ),
			'step'      => Request::posted_key( self::STEP ),
			'one_click' => 'One-Click' === Request::posted_text( 'List-Unsubscribe', 20 ),
			'privacy'   => Request::posted_flag( 'rl_privacy' ),
			'terms'     => Request::posted_flag( 'rl_terms' ),
			'offers'    => Request::posted_flag( 'rl_offers' ),
			'return'    => Request::posted_key( LessonInvite::RETURN_FIELD ),
		);
	}

	public static function handle( string $token, bool $post, bool $stop, array $fields = array(), ?RsvpAnswer $preselect = null, string $done = '' ): array {
		if ( RsvpRate::blocked() || ! Tokens::well_formed( $token ) ) {
			return self::generic();
		}
		if ( $stop ) {
			return self::stop( $token, $post, $fields );
		}
		if ( ! $post ) {
			$ctx = RsvpService::resolve( $token );
			if ( null === $ctx || ! RsvpService::open( $ctx ) ) {
				return self::generic();
			}
			return self::page( RsvpPage::answer( $ctx, $token, $preselect, $done ) );
		}
		$secret = (string) ( $fields['secret'] ?? '' );
		if ( 'register' === ( $fields['step'] ?? '' ) ) {
			$result = RsvpService::register_guest(
				$token,
				$secret,
				array(
					'privacy' => ! empty( $fields['privacy'] ),
					'terms'   => ! empty( $fields['terms'] ),
					'offers'  => ! empty( $fields['offers'] ),
				)
			);
			if ( 'invalid' === $result ) {
				return self::generic();
			}
			return self::redirect( add_query_arg( 'rl_done', $result, self::url( $token ) ) );
		}
		$answer = RsvpAnswer::from_slug( (string) ( $fields['answer'] ?? '' ) ) ?? RsvpAnswer::NONE;
		$result = RsvpService::answer_by_token( $token, $secret, $answer );
		if ( 'invalid' === $result['state'] ) {
			return self::generic();
		}
		$done = 'full' === $result['state'] ? 'full' : ( 'not_offered' === $result['state'] ? '' : $result['outcome'] );
		if ( 'lesson' === ( $fields['return'] ?? '' ) && null !== $result['ctx'] ) {
			$lesson = Links::unit( (int) $result['ctx']['unit_id'], (int) $result['ctx']['course_id'] );
			if ( '' !== $lesson ) {
				return self::redirect( ( '' === $done ? $lesson : add_query_arg( 'rl_done', $done, $lesson ) ) . '#' . LessonInvite::ANCHOR );
			}
		}
		return self::redirect( '' === $done ? self::url( $token ) : add_query_arg( 'rl_done', $done, self::url( $token ) ) );
	}

	private static function stop( string $token, bool $post, array $fields ): array {
		if ( $post ) {
			if ( ! RsvpService::stop_guest( $token ) ) {
				return self::generic();
			}
			return self::page( RsvpPage::stopped() );
		}
		if ( null === RsvpService::resolve( $token ) ) {
			return self::generic();
		}
		unset( $fields );
		return self::page( RsvpService::stopped( $token ) ? RsvpPage::stopped() : RsvpPage::stop_question( $token ) );
	}

	private static function generic(): array {
		RsvpRate::fail();
		return array(
			'status'   => 404,
			'headers'  => RsvpPage::HEADERS,
			'html'     => RsvpPage::generic(),
			'redirect' => '',
		);
	}

	private static function page( string $body ): array {
		return array(
			'status'   => 200,
			'headers'  => RsvpPage::HEADERS,
			'html'     => $body,
			'redirect' => '',
		);
	}

	private static function redirect( string $url ): array {
		return array(
			'status'   => 303,
			'headers'  => RsvpPage::HEADERS,
			'html'     => '',
			'redirect' => $url,
		);
	}

	private static function emit( array $response ): void {
		status_header( $response['status'] );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( '' !== $response['redirect'] ) {
			header( 'Location: ' . esc_url_raw( $response['redirect'] ), true, 303 );
			exit;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		RsvpPage::output( $response['html'] );
		exit;
	}

	private static function pretty(): bool {
		global $wp_rewrite;
		return $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite->using_permalinks() : '' !== (string) get_option( 'permalink_structure' );
	}
}
