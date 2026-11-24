<?php

namespace RoosterLMS\Attendance;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class DoorRoute {

	public const DOOR_VAR = 'rooster_lms_door';

	public const TICKET_VAR = 'rooster_lms_ticket';

	public const DOOR_BASE = 'rooster-lms/door';

	public const TICKET_BASE = 'rooster-lms/ticket';

	public const HEADERS = array(
		'Referrer-Policy'        => 'no-referrer',
		'Cache-Control'          => 'no-store, private',
		'X-Robots-Tag'           => 'noindex, nofollow',
		'X-Content-Type-Options' => 'nosniff',
	);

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
		add_rewrite_rule( '^' . self::DOOR_BASE . '/([0-9]{1,20})/?$', 'index.php?' . self::DOOR_VAR . '=$matches[1]', 'top' );
		add_rewrite_rule( '^' . self::TICKET_BASE . '/(T\.[ie][0-9]{1,19}\.[0-9a-f]{20})/?$', 'index.php?' . self::TICKET_VAR . '=$matches[1]', 'top' );
	}

	public static function query_vars( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = self::DOOR_VAR;
			$vars[] = self::TICKET_VAR;
		}
		return $vars;
	}

	public static function door_url( int $occurrence_id ): string {
		return self::pretty() ? home_url( '/' . self::DOOR_BASE . '/' . $occurrence_id . '/' ) : add_query_arg( self::DOOR_VAR, $occurrence_id, home_url( '/' ) );
	}

	public static function ticket_url( string $code ): string {
		return self::pretty() ? home_url( '/' . self::TICKET_BASE . '/' . $code . '/' ) : add_query_arg( self::TICKET_VAR, $code, home_url( '/' ) );
	}

	public static function ticket_png_url( string $code ): string {
		return add_query_arg( 'format', 'png', self::ticket_url( $code ) );
	}

	public static function parse_request( $wp ): void {
		$vars   = $wp instanceof \WP && is_array( $wp->query_vars ) ? $wp->query_vars : array();
		$door   = isset( $vars[ self::DOOR_VAR ] ) && is_scalar( $vars[ self::DOOR_VAR ] ) ? absint( $vars[ self::DOOR_VAR ] ) : 0;
		$ticket = isset( $vars[ self::TICKET_VAR ] ) && is_string( $vars[ self::TICKET_VAR ] ) ? $vars[ self::TICKET_VAR ] : '';
		if ( $door > 0 ) {
			self::emit( self::door( $door, get_current_user_id() ) );
		}
		if ( '' !== $ticket ) {
			$format = \RoosterLMS\UI\TableRequest::get( 'format' );
			self::emit( self::ticket( $ticket, is_string( $format ) && 'png' === $format ) );
		}
	}

	public static function door( int $occurrence_id, int $user_id ): array {
		if ( $user_id <= 0 ) {
			return self::response( 302, '', \RoosterLMS\Account\AccountUrls::login_url( self::door_url( $occurrence_id ) ) );
		}
		try {
			list( $o, $s, $scope ) = DoorCheckin::context( $occurrence_id, $user_id );
		} catch ( DomainError $e ) {
			$forbidden = ErrorCode::FORBIDDEN === $e->error;
			return self::response( $forbidden ? 403 : 404, DoorPage::refused( $forbidden ) );
		}
		return self::response( 200, DoorPage::html( $o, $s, $scope ) );
	}

	public static function ticket( string $code, bool $png = false ): array {
		$ticket = Tickets::resolve( $code );
		if ( null === $ticket ) {
			return self::response( 404, TicketView::unknown() );
		}
		if ( $png ) {
			$out         = self::response( 200, '' );
			$out['body'] = TicketView::png( self::ticket_url( $ticket['code'] ) );
			$out['type'] = 'image/png';
			return $out;
		}
		return self::response( 200, TicketView::page( $ticket ) );
	}

	private static function response( int $status, string $html, string $redirect = '' ): array {
		return array(
			'status'   => $status,
			'headers'  => self::HEADERS,
			'html'     => $html,
			'redirect' => $redirect,
			'body'     => '',
			'type'     => 'text/html',
		);
	}

	private static function emit( array $response ): void {
		status_header( $response['status'] );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( '' !== $response['redirect'] ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $response['redirect'] ), 302 );
			exit;
		}
		if ( 'image/png' === $response['type'] ) {
			header( 'Content-Type: image/png' );
			\RoosterLMS\Core\Output::body( $response['body'] );
			exit;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		DoorPage::output( $response['html'] );
		exit;
	}

	private static function pretty(): bool {
		global $wp_rewrite;
		return $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite->using_permalinks() : '' !== (string) get_option( 'permalink_structure' );
	}
}
