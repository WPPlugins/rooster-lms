<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Blocks\Request as BlocksRequest;

defined( 'ABSPATH' ) || exit;

final class DownloadRoute {

	public const VAR = 'rl_download';

	public const PATH = 'rl_path';

	public const NONCE = 'rooster_lms_download_';

	public const ID_PLACEHOLDER = '__id__';

	private const ROUTES = array(
		'export'         => array( '#^/exports/[A-Za-z0-9_.-]{1,4096}$#', array( 'lang' ) ),
		'invitees'       => array( '#^/invitations/\d{1,20}/invitees$#', array( 'format', 'answer', 'lang' ) ),
		'roster'         => array( '#^/orgs/\d{1,20}/offerings/\d{1,20}/roster$#', array( 'format', 'status', 'lang' ) ),
		'staff_template' => array( '#^/orgs/\d{1,20}/staff-imports/template$#', array( 'lang' ) ),
		'h5p_export'     => array( '#^/h5p/contents/\d{1,20}/export$#', array() ),
		'answers_print'  => array( '#^/reports/answers/print$#', array( 'item_id', 'org', 'cohort', 'user', 'every', 'mode', 'lang' ) ),
	);

	private static bool $registered = false;

	private static bool $serving = false;

	public static function serving(): bool {
		return self::$serving;
	}

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
	}

	public static function url( string $key, string $path, array $args = array() ): string {
		if ( ! isset( self::ROUTES[ $key ] ) ) {
			return '';
		}
		$query = array(
			self::VAR  => $key,
			self::PATH => $path,
		);
		foreach ( self::ROUTES[ $key ][1] as $name ) {
			if ( isset( $args[ $name ] ) && '' !== (string) $args[ $name ] ) {
				$query[ $name ] = (string) $args[ $name ];
			}
		}
		$query['_wpnonce'] = wp_create_nonce( self::NONCE . $key );
		return add_query_arg( array_map( 'rawurlencode', $query ), home_url( '/' ) );
	}

	public static function resolve( string $key, string $path, string $nonce, int $user, array $query ): array {
		$out = array(
			'status'   => 0,
			'route'    => '',
			'params'   => array(),
			'redirect' => '',
		);
		if ( '' === $key ) {
			return $out;
		}
		$route = self::ROUTES[ $key ] ?? null;
		if ( null === $route || 1 !== preg_match( $route[0], $path ) ) {
			$out['status'] = 400;
			return $out;
		}
		if ( $user <= 0 ) {
			$out['status']   = 302;
			$out['redirect'] = \RoosterLMS\Account\AccountUrls::login_url( (string) wp_get_referer() );
			return $out;
		}
		if ( ! wp_verify_nonce( $nonce, self::NONCE . $key ) ) {
			$out['status'] = 403;
			return $out;
		}
		foreach ( $route[1] as $name ) {
			if ( isset( $query[ $name ] ) && is_scalar( $query[ $name ] ) && '' !== (string) $query[ $name ] ) {
				$out['params'][ $name ] = (string) $query[ $name ];
			}
		}
		$out['status'] = 200;
		$out['route']  = '/' . Controller::NAMESPACE . $path;
		return $out;
	}

	public static function serve(): void {
		$key = BlocksRequest::key( self::VAR );
		if ( '' === $key ) {
			return;
		}
		$query = array();
		foreach ( array_unique( array_merge( ...array_column( self::ROUTES, 1 ) ) ) as $name ) {
			$value = BlocksRequest::text( $name, 20 );
			if ( '' !== $value ) {
				$query[ $name ] = $value;
			}
		}
		$a = self::resolve( $key, BlocksRequest::text( self::PATH, 4200 ), BlocksRequest::key( '_wpnonce' ), get_current_user_id(), $query );
		nocache_headers();
		if ( 302 === $a['status'] ) {
			wp_safe_redirect( \RoosterLMS\Admin\View::sign( $a['redirect'] ) );
			exit;
		}
		if ( 200 !== $a['status'] ) {
			self::refuse( $a['status'] );
		}
		$request = new \WP_REST_Request( 'GET', $a['route'] );
		$request->set_query_params( $a['params'] );
		self::$serving = true;
		$response = rest_do_request( $request );
		self::refuse( $response->get_status() >= 400 ? $response->get_status() : 404 );
	}

	private static function refuse( int $status ): void {
		$message = 403 === $status
			? __( 'This download link has expired or is not yours. Go back to the page, reload it and try again.', 'rooster-lms' )
			: __( 'This download is not available.', 'rooster-lms' );
		wp_die( esc_html( $message ), esc_html__( 'Download', 'rooster-lms' ), array( 'response' => (int) max( 400, min( 599, $status ) ) ) );
	}
}
