<?php

namespace RoosterLMS\Messages;

defined( 'ABSPATH' ) || exit;

final class TemplateEngine {

	private const TOKEN = '/\{\{\s*(.*?)\s*\}\}/us';

	public static function render( string $text, callable $resolver, string $mode = 'html', ?callable $is_html = null ): string {
		if ( '' === $text || ! str_contains( $text, '{{' ) ) {
			return $text;
		}
		$mode    = 'text' === $mode ? 'text' : 'html';
		$is_html = $is_html ?? array( Placeholders::class, 'is_html' );
		$out     = preg_replace_callback(
			self::TOKEN,
			static fn( array $m ): string => self::one( (string) $m[1], $resolver, $mode, $is_html ),
			$text
		);
		return null === $out ? (string) preg_replace( '/\{\{.*?\}\}/s', '', $text ) : $out;
	}

	public static function tokens( string $text ): array {
		if ( ! preg_match_all( self::TOKEN, $text, $all ) ) {
			return array();
		}
		$out = array();
		foreach ( $all[1] as $inner ) {
			if ( 1 === preg_match( '/^([a-z0-9_]+\.[a-z0-9_]+)/', trim( (string) $inner ), $nm ) ) {
				$out[] = $nm[1];
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function one( string $inner, callable $resolver, string $mode, callable $is_html ): string {
		$inner = trim( str_replace( "\xc2\xa0", ' ', $inner ) );
		if ( 1 !== preg_match( '/^([a-z0-9_]+)\.([a-z0-9_]+)/', $inner, $nm ) ) {
			return '';
		}
		$name   = $nm[1] . '.' . $nm[2];
		$params = self::params( substr( $inner, strlen( $nm[0] ) ) );
		$value  = (string) ( $resolver( $name, $params ) ?? '' );
		if ( '' === $value ) {
			$fallback = $params['fallback'] ?? ( $params['default'] ?? '' );
			if ( '' === $fallback ) {
				return '';
			}
			return 'html' === $mode ? esc_html( $fallback ) : $fallback;
		}
		$before = (string) ( $params['before'] ?? '' );
		$before = 'html' === $mode ? esc_html( $before ) : $before;
		if ( $is_html( $name ) ) {
			return $before . ( 'text' === $mode ? trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) ) : $value );
		}
		if ( 'text' === $mode ) {
			return $before . $value;
		}
		return $before . ( Placeholders::is_url( $name ) ? esc_url( $value ) : esc_html( $value ) );
	}

	public static function params( string $s ): array {
		$s = trim( $s );
		if ( '' === $s ) {
			return array();
		}
		if ( '|' === $s[0] ) {
			$s = trim( substr( $s, 1 ) );
		}
		$out   = array();
		$frags = preg_split( '/,(?=(?:[^\'"]|\'[^\']*\'|"[^"]*")*$)/', $s );
		foreach ( (array) $frags as $frag ) {
			$frag = trim( (string) $frag );
			if ( '' === $frag || ! str_contains( $frag, ':' ) ) {
				continue;
			}
			list( $k, $v ) = explode( ':', $frag, 2 );
			$k             = sanitize_key( trim( $k ) );
			$v             = trim( $v );
			if ( strlen( $v ) >= 2 && ( ( "'" === $v[0] && "'" === substr( $v, -1 ) ) || ( '"' === $v[0] && '"' === substr( $v, -1 ) ) ) ) {
				$v = substr( $v, 1, -1 );
			}
			if ( '' !== $k ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}
}
