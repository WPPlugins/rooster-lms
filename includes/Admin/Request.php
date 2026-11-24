<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class Request {

	private static ?array $verified = null;

	private const UNVERIFIED = array( 'none', 'rooster_lms_unverified', 'rooster_lms_unverified' );

	public const ORG_TABS = array( 'details', 'members', 'catalogue', 'branding', 'structure', 'locations', 'job_roles', 'registration', 'programme', 'assessments', 'settings' );

	public const ID_FIELD = 'rl_id';

	public const COUNT_ARGS = array( 'rooster_lms_n1', 'rooster_lms_n2', 'rooster_lms_n3' );

	public const CATEGORY_TABS = array( 'course', 'lesson' );

	public const ACTIONS = array( 'list', 'new', 'edit', 'wizard' );

	public const ORDERBY = array( 'name', 'status', 'percent', 'completed_at', 'enrolled_at' );

	public const SEARCH_MAX = 100;

	private static function raw( string $key, string $kind = 'text' ): ?string {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return null;
		}
		if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
			return null;
		}
		return match ( $kind ) {
			'key' => sanitize_key( wp_unslash( (string) $_GET[ $key ] ) ),
			'slug' => sanitize_title( wp_unslash( (string) $_GET[ $key ] ) ),
			default => sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ),
		};
	}

	public static function page(): string {
		return (string) ( $GLOBALS['plugin_page'] ?? '' );
	}

	public static function post_type(): string {
		return (string) ( $GLOBALS['typenow'] ?? '' );
	}

	public static function has( string $key ): bool {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return false;
		}
		return isset( $_GET[ $key ] );
	}

	public static function translating(): bool {
		return isset( $_GET['trid'] ) || isset( $_GET['from_post'] ) || isset( $_GET['new_lang'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a multilingual plugin's presence-only, read-only argument (see the docblock).
	}

	public static function query_local_url( string $key ): string {
		$raw = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? esc_url_raw( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only argument (see the docblock).
		return '' !== $raw ? (string) wp_validate_redirect( $raw, '' ) : '';
	}

	public static function query_link_text( string $key, int $max = 200 ): string {
		$raw = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a read-only argument (see the docblock).
		return mb_substr( sanitize_text_field( rawurldecode( $raw ) ), 0, $max );
	}

	public static function int( string $key ): int {
		$raw = self::raw( $key );
		return null === $raw ? 0 : absint( $raw );
	}

	public static function ints( string $key ): array {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return array();
		}
		$raw = isset( $_GET[ $key ] ) ? map_deep( wp_unslash( $_GET[ $key ] ), 'sanitize_text_field' ) : null;
		if ( is_array( $raw ) ) {
			return self::int_list( $raw );
		}
		return is_scalar( $raw ) ? self::int_list( explode( ',', (string) $raw ) ) : array();
	}

	public static function keys( string $key ): array {
		if ( ! isset( $_GET['rooster_view'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['rooster_view'] ) ), 'rooster_admin_view' ) ) {
			return array();
		}
		return isset( $_GET[ $key ] ) && is_array( $_GET[ $key ] ) ? self::key_list( (array) map_deep( wp_unslash( $_GET[ $key ] ), 'sanitize_key' ) ) : array();
	}

	public static function text( string $key, int $max = 190 ): string {
		$raw = self::raw( $key );
		return null === $raw ? '' : mb_substr( trim( sanitize_text_field( $raw ) ), 0, $max );
	}

	public static function flag( string $key ): bool {
		return '1' === self::raw( $key );
	}

	private static function int_list( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			$id = is_scalar( $value ) ? absint( trim( (string) $value ) ) : 0;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
			if ( count( $out ) >= 500 ) {
				break;
			}
		}
		return $out;
	}

	private static function key_list( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			$key = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
			if ( '' !== $key && ! in_array( $key, $out, true ) ) {
				$out[] = $key;
			}
			if ( count( $out ) >= 100 ) {
				break;
			}
		}
		return $out;
	}

	public static function key( string $key ): string {
		$raw = self::raw( $key, 'key' );
		return null === $raw ? '' : $raw;
	}

	public static function paged(): int {
		return max( 1, self::int( 'paged' ) );
	}

	public static function search(): string {
		$raw = self::raw( 's' );
		if ( null === $raw ) {
			return '';
		}
		return mb_substr( trim( sanitize_text_field( $raw ) ), 0, self::SEARCH_MAX );
	}

	public static function tab( array $allowed = self::ORG_TABS ): string {
		$tab = self::key( 'tab' );
		return in_array( $tab, $allowed, true ) ? $tab : (string) ( $allowed[0] ?? '' );
	}

	public static function slug( string $key ): string {
		$raw = self::raw( $key, 'slug' );
		return null === $raw ? '' : $raw;
	}

	public static function posted_nonce_valid( string $field, string $action ): bool {
		if ( ! isset( $_POST[ $field ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), $action ) ) {
			return false;
		}
		self::$verified = array( 'post', $field, $action );
		return true;
	}

	public static function check_referer( string $action, string $field = '_wpnonce' ): void {
		check_admin_referer( $action, $field );
		self::$verified = array( self::is_link() ? 'get' : 'form', $field, $action );
	}

	public static function is_link(): bool {
		return empty( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence only, no value: a read-only argument (see the docblock).
	}

	public static function check_referer_any( array $actions, string $field = '_wpnonce' ): string {
		foreach ( $actions as $action ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ?? '' ) ), (string) $action ) ) {
				continue;
			}
			self::check_referer( (string) $action, $field );
			return (string) $action;
		}
		self::check_referer( (string) ( $actions[0] ?? 'rooster_lms_none' ), $field );
		return '';
	}

	public static function with_posted( array $fields, callable $call ) {
		foreach ( $fields as $key => $value ) {
			$_POST[ $key ] = $value;
		}
		try {
			return $call();
		} finally {
			foreach ( array_keys( $fields ) as $key ) {
				unset( $_POST[ $key ] );
			}
		}
	}

	public static function verified(): bool {
		return null !== self::$verified;
	}

	public static function forget(): void {
		self::$verified = null;
	}

	private static function field( string $key, string $kind, string $name = '' ) {
		list( $source, $nonce, $action ) = self::$verified ?? self::UNVERIFIED;
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $nonce ] ?? $_REQUEST[ $nonce ] ?? '' ) ), $action ) ) {
			return null;
		}
		if ( 'get' !== $source ) {
			if ( ! isset( $_POST[ $key ] ) ) {
				return null;
			}
			return match ( $kind ) {
				'has'      => true,
				'text'     => is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : null,
				'key'      => is_scalar( $_POST[ $key ] ) ? sanitize_key( wp_unslash( (string) $_POST[ $key ] ) ) : null,
				'int'      => is_scalar( $_POST[ $key ] ) ? absint( wp_unslash( $_POST[ $key ] ) ) : null,
				'textarea' => is_scalar( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST[ $key ] ) ) : null,
				'url'      => is_scalar( $_POST[ $key ] ) ? sanitize_url( wp_unslash( (string) $_POST[ $key ] ) ) : null,
				'slug'     => is_string( $_POST[ $key ] ) ? sanitize_title( wp_unslash( $_POST[ $key ] ) ) : null,
				'html'     => is_string( $_POST[ $key ] ) ? wp_kses_post( wp_unslash( $_POST[ $key ] ) ) : null,
				'texts'    => is_array( $_POST[ $key ] ) ? (array) map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_text_field' ) : null,
				'urls'     => is_array( $_POST[ $key ] ) ? (array) map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_url' ) : null,
				'ascii'    => isset( $_POST[ $key ][ $name ] ) && is_string( $_POST[ $key ][ $name ] ) ? (string) filter_var( wp_unslash( $_POST[ $key ][ $name ] ), FILTER_CALLBACK, array( 'options' => array( self::class, 'printable_ascii' ) ) ) : null,
				'password' => is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password as typed, as core reads it: only hashed or compared, never stored or printed.
				default    => null,
			};
		}
		if ( ! isset( $_GET[ $key ] ) ) {
			return null;
		}
		return match ( $kind ) {
			'has'      => true,
			'text'     => is_scalar( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) : null,
			'key'      => is_scalar( $_GET[ $key ] ) ? sanitize_key( wp_unslash( (string) $_GET[ $key ] ) ) : null,
			'int'      => is_scalar( $_GET[ $key ] ) ? absint( wp_unslash( $_GET[ $key ] ) ) : null,
			'textarea' => is_scalar( $_GET[ $key ] ) ? sanitize_textarea_field( wp_unslash( (string) $_GET[ $key ] ) ) : null,
			'url'      => is_scalar( $_GET[ $key ] ) ? sanitize_url( wp_unslash( (string) $_GET[ $key ] ) ) : null,
			'slug'     => is_string( $_GET[ $key ] ) ? sanitize_title( wp_unslash( $_GET[ $key ] ) ) : null,
			'texts'    => is_array( $_GET[ $key ] ) ? (array) map_deep( wp_unslash( $_GET[ $key ] ), 'sanitize_text_field' ) : null,
			'urls'     => is_array( $_GET[ $key ] ) ? (array) map_deep( wp_unslash( $_GET[ $key ] ), 'sanitize_url' ) : null,
			default    => null,
		};
	}

	public static function posted_has( string $key ): bool {
		return true === self::field( $key, 'has' );
	}

	public static function posted_key( string $key ): string {
		return (string) self::field( $key, 'key' );
	}

	public static function posted_int( string $key ): int {
		return (int) self::field( $key, 'int' );
	}

	public static function posted_optional_int( string $key ): ?int {
		$value = self::field( $key, 'text' );
		if ( null === $value ) {
			return null;
		}
		$value = trim( $value );
		return '' === $value ? null : absint( $value );
	}

	public static function posted_id(): int {
		return self::posted_int( self::ID_FIELD );
	}

	public static function posted_text( string $key, int $max = 190 ): string {
		return mb_substr( trim( (string) self::field( $key, 'text' ) ), 0, $max );
	}

	public static function posted_textarea( string $key, int $max = 2000 ): string {
		return mb_substr( trim( (string) self::field( $key, 'textarea' ) ), 0, $max );
	}

	public static function posted_flag( string $key ): bool {
		return '1' === self::posted_key( $key );
	}

	public static function posted_ints( string $key ): array {
		return self::int_list( self::posted_array( $key ) );
	}

	public static function posted_id_list( string $key ): array {
		$value = self::field( $key, 'text' );
		return null !== $value ? self::int_list( explode( ',', $value ) ) : self::posted_ints( $key );
	}

	public static function posted_keys( string $key ): array {
		return self::key_list( self::posted_array( $key ) );
	}

	public static function posted_value( string $key ): string|array|null {
		return self::field( $key, 'texts' ) ?? self::field( $key, 'text' );
	}

	public static function posted_kept( string $key ): string|array|null {
		return self::field( $key, 'texts' ) ?? self::field( $key, 'textarea' );
	}

	public static function posted_url( string $key ): string {
		return (string) preg_replace( '/(?:%20)+$/', '', (string) self::field( $key, 'url' ) );
	}

	public static function posted_link( string $key, int $max = 500 ): string {
		$url = self::posted_url( $key );
		return '' !== $url ? $url : self::posted_text( $key, $max );
	}

	public static function posted_slug( string $key, int $max = 100 ): string {
		$slug = self::field( $key, 'slug' );
		return null === $slug ? '' : sanitize_title( mb_substr( rawurldecode( $slug ), 0, $max ) );
	}

	public static function posted_password( string $key ): string {
		return (string) self::field( $key, 'password' );
	}

	public static function posted_array( string $key ): array {
		return (array) self::field( $key, 'texts' );
	}

	public static function posted_fields( string $key ): array {
		$urls = (array) self::field( $key, 'urls' );
		$out  = array();
		foreach ( self::posted_array( $key ) as $name => $value ) {
			$name = (string) $name;
			if ( sanitize_key( $name ) !== $name || '' === $name ) {
				continue;
			}
			$out[ $name ] = self::is_url_name( $name ) ? self::url_value( $urls[ $name ] ?? null ) : $value;
		}
		return $out;
	}

	public static function posted_rows( string $key ): array {
		$urls = (array) self::field( $key, 'urls' );
		$out  = array();
		foreach ( self::posted_array( $key ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean = array();
			foreach ( $row as $name => $value ) {
				$name = (string) $name;
				if ( '' === $name || sanitize_key( $name ) !== $name || ! is_scalar( $value ) ) {
					continue;
				}
				$clean[ $name ] = self::is_url_name( $name ) ? self::url_value( $urls[ $index ][ $name ] ?? null ) : (string) $value;
			}
			$out[] = $clean;
		}
		return $out;
	}

	private static function is_url_name( string $name ): bool {
		return 'url' === $name || str_ends_with( $name, '_url' );
	}

	private static function url_value( $value ): string {
		return is_scalar( $value ) ? (string) preg_replace( '/(?:%20)+$/', '', trim( (string) $value ) ) : '';
	}

	public static function posted_html( string $key, callable $sanitizer ): string {
		$html = self::field( $key, 'html' );
		return is_string( $html ) ? (string) $sanitizer( $html ) : '';
	}

	public static function printable_ascii( string $value ): string {
		return (string) preg_replace( '/[^\x20-\x7E]/', '', $value );
	}

	public static function posted_ascii_in( string $key, string $name ): string {
		return trim( (string) self::field( $key, 'ascii', $name ) );
	}

	public static function posted_upload( string $key ): ?array {
		list( $source, $nonce, $action ) = self::$verified ?? self::UNVERIFIED;
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $nonce ] ?? $_REQUEST[ $nonce ] ?? '' ) ), $action ) ) {
			return null;
		}
		if ( 'get' === $source || ! isset( $_FILES[ $key ]['tmp_name'] ) || ! is_string( $_FILES[ $key ]['tmp_name'] ) ) {
			return null;
		}
		$tmp = sanitize_text_field( $_FILES[ $key ]['tmp_name'] );
		return array(
			'name'     => isset( $_FILES[ $key ]['name'] ) && is_string( $_FILES[ $key ]['name'] ) ? sanitize_file_name( $_FILES[ $key ]['name'] ) : '',
			'tmp_name' => is_uploaded_file( $tmp ) ? $tmp : '',
			'size'     => isset( $_FILES[ $key ]['size'] ) ? absint( $_FILES[ $key ]['size'] ) : 0,
			'error'    => isset( $_FILES[ $key ]['error'] ) ? absint( $_FILES[ $key ]['error'] ) : 0,
		);
	}

	public static function action(): string {
		$action = self::key( 'action' );
		return in_array( $action, self::ACTIONS, true ) ? $action : 'list';
	}

	public static function org(): int {
		return self::int( 'org' );
	}

	public static function course(): int {
		return self::int( 'course' );
	}

	public static function status(): ?ProgressStatus {
		$slug = self::key( 'status' );
		return '' === $slug ? null : ProgressStatus::from_slug( $slug );
	}

	public static function orderby(): string {
		$orderby = self::key( 'orderby' );
		return in_array( $orderby, self::ORDERBY, true ) ? $orderby : 'name';
	}

	public static function order(): string {
		return 'desc' === self::key( 'order' ) ? 'desc' : 'asc';
	}

	public static function notice_counts(): array {
		$out = array();
		foreach ( self::COUNT_ARGS as $arg ) {
			$out[] = self::int( $arg );
		}
		return $out;
	}

	public static function notice(): string {
		$key = self::key( Notices::ARG );
		return Notices::exists( $key ) ? $key : '';
	}
}
