<?php

namespace RoosterLMS\Account;

use RoosterLMS\Core\Settings;
use RoosterLMS\Elementor\AccountLinks;

defined( 'ABSPATH' ) || exit;

final class AccountUrls {

	public const SECTION_ARG = 'rl_section';

	public const MODE_ARG = 'rl_mode';

	public static function page_id(): int {
		$page_id = (int) Settings::get( 'account_page_id' );
		if ( $page_id <= 0 ) {
			return 0;
		}
		$status = get_post_status( $page_id );
		return in_array( $status, array( 'publish', 'private' ), true ) ? $page_id : 0;
	}

	public static function has_page(): bool {
		return self::page_id() > 0;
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

	public static function url( string $section = '', string $mode = '', array $args = array() ): string {
		$base = self::page_url();
		if ( '' === $base ) {
			return wp_login_url();
		}
		$query = array();
		if ( '' !== $section ) {
			$query[ self::SECTION_ARG ] = sanitize_key( $section );
		}
		if ( in_array( $mode, array( AccountMode::STAFF->value, AccountMode::LEARNER->value ), true ) ) {
			$query[ self::MODE_ARG ] = $mode;
		}
		foreach ( $args as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$query[ sanitize_key( (string) $key ) ] = (string) $value;
			}
		}
		return array() === $query ? $base : add_query_arg( urlencode_deep( $query ), $base );
	}

	public static function login_url( string $back = '' ): string {
		$base = self::page_url();
		if ( '' === $base ) {
			return wp_login_url( $back );
		}
		$same = untrailingslashit( (string) strtok( $back, '#' ) ) === untrailingslashit( $base );
		return '' !== $back && ! $same ? add_query_arg( 'redirect_to', rawurlencode( $back ), $base ) : $base;
	}

	public static function requested_back(): string {
		return \RoosterLMS\Blocks\Request::local_url( 'redirect_to' );
	}

	public static function logout_url(): string {
		$base = self::page_url();
		return wp_logout_url( '' !== $base ? $base : home_url( '/' ) );
	}

	public static function is_account_request(): bool {
		$page_id = self::page_id();
		if ( $page_id <= 0 || ! is_page() ) {
			return false;
		}
		$current = (int) get_queried_object_id();
		if ( $current === $page_id ) {
			return true;
		}
		return in_array( $current, array_map( 'intval', \RoosterLMS\I18n\Providers::current()->post_translations( $page_id ) ), true );
	}
}
