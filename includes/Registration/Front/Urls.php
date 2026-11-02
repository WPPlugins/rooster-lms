<?php

namespace RoosterLMS\Registration\Front;

use RoosterLMS\Core\Settings;
use RoosterLMS\Elementor\AccountLinks;

defined( 'ABSPATH' ) || exit;

final class Urls {

	public const STATUS_ARG = 'rl_reg';

	public static function page_id(): int {
		$page_id = (int) Settings::get( 'registration_page_id' );
		if ( $page_id <= 0 ) {
			return 0;
		}
		return in_array( get_post_status( $page_id ), array( 'publish', 'private' ), true ) ? $page_id : 0;
	}

	public static function page_url(): string {
		$page_id = self::page_id();
		if ( $page_id <= 0 ) {
			return '';
		}
		$url = AccountLinks::page_url( $page_id );
		if ( '' === $url ) {
			$link = get_permalink( $page_id );
			$url  = is_string( $link ) ? $link : '';
		}
		return $url;
	}

	public static function register_url(): string {
		$url = self::page_url();
		return '' !== $url ? $url : wp_registration_url();
	}

	public static function takes_over(): bool {
		return (bool) Settings::get( 'registration_takeover' ) && self::page_id() > 0;
	}

	public static function filter_register_url( $url ) {
		if ( ! self::takes_over() ) {
			return $url;
		}
		$page = self::page_url();
		return '' !== $page ? $page : $url;
	}

	public static function redirect_login_register(): void {
		$target = self::takeover_target();
		if ( '' === $target ) {
			return;
		}
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( $target ) );
		self::halt();
	}

	public static function takeover_target(): string {
		if ( ! self::takes_over() ) {
			return '';
		}
		$page = self::page_url();
		if ( '' === $page ) {
			return '';
		}
		$flow = \RoosterLMS\Blocks\Request::slug( Fields::FLOW_ARG );
		$flow = '' === $flow ? \RoosterLMS\Blocks\Request::slug( 'rlpa_flow' ) : $flow;
		return '' !== $flow ? add_query_arg( Fields::FLOW_ARG, rawurlencode( $flow ), $page ) : $page;
	}

	public static function confirm_url( string $token ): string {
		return rest_url( 'rooster-lms/v1/register/confirm/' . $token );
	}

	public static function outcome_url( string $status ): string {
		$page = self::page_url();
		return add_query_arg( self::STATUS_ARG, $status, '' !== $page ? $page : wp_login_url() );
	}

	public static function login_message( $message ) {
		$status = \RoosterLMS\Blocks\Request::key( self::STATUS_ARG );
		$text   = '' !== $status ? RegisterBlock::status_text( $status ) : '';
		if ( '' === $text ) {
			return $message;
		}
		return (string) $message . '<p class="message">' . esc_html( $text ) . '</p>';
	}

	public static $halt = null;

	public static function halt(): void {
		if ( is_callable( self::$halt ) ) {
			( self::$halt )();
			return;
		}
		exit;
	}
}
