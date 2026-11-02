<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Data\DbError;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Uses;

defined( 'ABSPATH' ) || exit;

final class AdminPost {

	public static function nonce_action( string $action ): string {
		return $action;
	}

	public static function form( string $action, int $id = 0, array $extra = array(), string $css = '' ): string {
		$html = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $css ? ' class="' . esc_attr( $css ) . '"' : '' ) . '>';
		return $html . self::fields( $action, $id, $extra );
	}

	public static function fields( string $action, int $id = 0, array $extra = array() ): string {
		$html  = '<input type="hidden" name="action" value="' . esc_attr( $action ) . '" />';
		$html .= '<input type="hidden" name="' . esc_attr( Request::ID_FIELD ) . '" value="' . esc_attr( (string) $id ) . '" />';
		foreach ( $extra as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::nonce_action( $action ) ) ) . '" />';
		return $html;
	}

	public static function verify( string $action, string $capability ): int {
		if ( ! current_user_can( $capability ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- one of AdminModule's *_CAP constants.
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
		Request::check_referer( self::nonce_action( $action ) );
		return Request::posted_id();
	}

	public static function actor(): Actor {
		return Actor::admin( get_current_user_id() );
	}

	public static function attempt( callable $callback, array $reasons = array() ): array {
		try {
			$out = $callback();
			return is_array( $out ) ? array( (string) $out[0], array_values( array_map( 'intval', (array) $out[1] ) ) ) : array( (string) $out, array() );
		} catch ( DomainError $e ) {
			return array( self::error_key( $e, $reasons ), array() );
		} catch ( DbError $e ) {
			return array( ErrorCode::DB->value, array() );
		}
	}

	public static function error_key( DomainError $e, array $reasons = array() ): string {
		$reason = is_string( $e->data['reason'] ?? null ) ? (string) $e->data['reason'] : '';
		if ( ErrorCode::INVALID === $e->error && '' !== $reason && isset( $reasons[ $reason ] ) && Notices::exists( $reasons[ $reason ] ) ) {
			return $reasons[ $reason ];
		}
		if ( ErrorCode::IN_USE === $e->error ) {
			return self::in_use( $e );
		}
		if ( ErrorCode::INVALID === $e->error && 'in_use' === $reason ) {
			return ErrorCode::IN_USE->value;
		}
		if ( ErrorCode::PROVIDER_FAILED === $e->error && 'h5p_hub' === ( $e->data['provider'] ?? '' ) ) {
			return 'h5p_hub_failed';
		}
		return Notices::provider_notice( $e, $e->error->value );
	}

	public static function in_use( DomainError $e, string $archive_url = '', string $archive_label = '' ): string {
		if ( ErrorCode::IN_USE !== $e->error ) {
			return self::error_key( $e );
		}
		$uses = Uses::of_error( $e );
		Notices::set_detail(
			ErrorCode::IN_USE->value,
			array(
				'type'         => 'error',
				'message'      => Uses::message( $uses['name'], $uses['uses'] ),
				'action_url'   => $archive_url,
				'action_label' => '' === $archive_url ? '' : ( '' !== $archive_label ? $archive_label : __( 'Archive it instead', 'rooster-lms' ) ),
			)
		);
		return ErrorCode::IN_USE->value;
	}

	public static function redirect( string $url, string $key, array $counts = array() ): void {
		wp_safe_redirect( \RoosterLMS\Admin\View::sign( Notices::url( $url, $key, $counts ) ) );
		exit;
	}

	public static function back( string $fallback ): string {
		$referer = wp_get_referer();
		if ( ! is_string( $referer ) || '' === $referer ) {
			return $fallback;
		}
		$path  = (string) wp_parse_url( $referer, PHP_URL_PATH );
		$admin = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
		if ( '' === $admin || ! str_starts_with( $path, $admin ) || 1 === preg_match( '#/admin-[a-z]+\.php$#', $path ) ) {
			return $fallback;
		}
		return remove_query_arg( array_merge( array( Notices::ARG ), Request::COUNT_ARGS ), $referer );
	}

	public const BACK_FIELD = 'rooster_lms_back';

	public static function back_field( string $url ): string {
		return '<input type="hidden" name="' . esc_attr( self::BACK_FIELD ) . '" value="' . esc_attr( $url ) . '" />';
	}

	public static function posted_back( string $fallback, array $args = array() ): string {
		$url = Request::posted_url( self::BACK_FIELD );
		if ( '' === $url || ! self::is_screen_url( $url ) ) {
			return $fallback;
		}
		$url  = remove_query_arg( array_merge( array( Notices::ARG ), Request::COUNT_ARGS ), $url );
		$args = array_filter( $args, static fn( $value ): bool => 0 !== $value && '' !== $value );
		return array() === $args ? $url : add_query_arg( $args, $url );
	}

	private static function is_screen_url( string $url ): bool {
		$admin = admin_url();
		if ( ! str_starts_with( $url, $admin ) ) {
			return false;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = (string) wp_parse_url( $admin, PHP_URL_PATH );
		if ( ! in_array( $path, array( $base . 'edit.php', $base . 'admin.php' ), true ) ) {
			return false;
		}
		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return isset( $query['page'] ) && is_string( $query['page'] ) && in_array( $query['page'], AdminModule::STRUCTURE_SLUGS, true );
	}

	public static function hidden_get( string $slug, array $args = array() ): string {
		$html = '';
		foreach ( array_merge(
			array(
				'post_type' => \RoosterLMS\Content\PostTypes::COURSE,
				'page'      => $slug,
			),
			$args
		) as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}
		return $html;
	}

	public static function require_cap( string $capability ): void {
		if ( ! current_user_can( $capability ) ) { // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- one of AdminModule's *_CAP constants.
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'rooster-lms' ), '', array( 'response' => 403 ) );
		}
	}
}
