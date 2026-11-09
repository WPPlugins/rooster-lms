<?php

namespace RoosterLMS\Messages;

use RoosterLMS\Core\Settings;
use RoosterLMS\UI\TableRequest;

defined( 'ABSPATH' ) || exit;

final class Tracking {

	public const ARG = 'rl_mt';

	public static function on(): bool {
		return true === Settings::get( 'msg_track' );
	}

	public function register(): void {
		add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
	}

	public static function sign( string $type, int $id, string $url = '' ): string {
		return substr( hash_hmac( 'sha256', $type . '|' . $id . '|' . $url, wp_salt( 'auth' ) ), 0, 32 );
	}

	public static function open_url( int $id ): string {
		return add_query_arg(
			array(
				self::ARG => 'o',
				'd'       => $id,
				's'       => self::sign( 'o', $id ),
			),
			home_url( '/' )
		);
	}

	public static function click_url( int $id, string $url ): string {
		return add_query_arg(
			array(
				self::ARG => 'c',
				'd'       => $id,
				'u'       => rawurlencode( $url ),
				's'       => self::sign( 'c', $id, $url ),
			),
			home_url( '/' )
		);
	}

	public static function instrument( string $html, int $id ): string {
		if ( $id <= 0 || '' === trim( $html ) ) {
			return $html;
		}
		$out   = preg_replace_callback(
			'/<a\b([^>]*?)href=(["\'])(.*?)\2([^>]*)>/i',
			static function ( array $m ) use ( $id ): string {
				$url = html_entity_decode( $m[3], ENT_QUOTES );
				$low = strtolower( trim( $url ) );
				if ( '' === $low || '#' === $low[0] || str_contains( $m[1] . $m[4], 'data-rl-notrack' ) || str_contains( $url, '{{' ) || str_contains( $low, self::ARG . '=' ) || ( ! str_starts_with( $low, 'http://' ) && ! str_starts_with( $low, 'https://' ) ) ) {
					return $m[0];
				}
				return '<a' . $m[1] . 'href=' . $m[2] . esc_url( self::click_url( $id, $url ) ) . $m[2] . $m[4] . '>';
			},
			$html
		);
		$html  = null === $out ? $html : $out;
		$pixel = '<img src="' . esc_url( self::open_url( $id ) ) . '" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;" />';
		if ( false !== stripos( $html, '</body>' ) ) {
			return (string) preg_replace( '/<\/body>/i', $pixel . '</body>', $html, 1 );
		}
		return $html . $pixel;
	}

	public static function serve(): void {
		$type = TableRequest::get( self::ARG );
		if ( ! is_string( $type ) || ! in_array( $type, array( 'o', 'c' ), true ) ) {
			return;
		}
		$answer = self::resolve( $type, TableRequest::get( 'd' ), TableRequest::get( 'u' ), TableRequest::get( 's' ) );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		if ( 'o' === $type ) {
			header( 'Content-Type: image/gif' );
			header( 'X-Content-Type-Options: nosniff' );
			\RoosterLMS\Core\Output::body( "\x47\x49\x46\x38\x39\x61\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF\x21\xF9\x04\x01\x00\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x01\x44\x00\x3B" );
			exit;
		}
		wp_redirect( $answer['redirect'], 302, 'Rooster LMS' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the address was signed with the message's ID (no open redirect).
		exit;
	}

	public static function resolve( string $type, $d, $u, $s ): array {
		$id   = is_scalar( $d ) ? absint( $d ) : 0;
		$sig  = is_string( $s ) ? sanitize_key( $s ) : '';
		$url  = 'c' === $type && is_string( $u ) ? $u : '';
		$home = home_url( '/' );
		$deny = array(
			'recorded' => false,
			'redirect' => $home,
		);
		if ( $id <= 0 || '' === $sig || ! hash_equals( self::sign( $type, $id, $url ), $sig ) ) {
			return $deny;
		}
		if ( 'o' === $type ) {
			MessageLog::opened( $id );
			return array(
				'recorded' => true,
				'redirect' => $home,
			);
		}
		$low = strtolower( $url );
		if ( ! str_starts_with( $low, 'http://' ) && ! str_starts_with( $low, 'https://' ) ) {
			return $deny;
		}
		MessageLog::clicked( $id );
		return array(
			'recorded' => true,
			'redirect' => esc_url_raw( $url ),
		);
	}
}
