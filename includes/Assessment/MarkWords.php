<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class MarkWords {

	public const MAX_CHARS = 5000;

	public const MAX_WORDS = 600;

	private const WORD = "/([\\p{L}\\p{N}\\p{M}]+(?:(?:['\\x{2019}\\-]|(?<=\\p{N})[.,](?=\\p{N}))[\\p{L}\\p{N}\\p{M}]+)*)/u";

	private const MARK = '/\*([^*\n]+)\*/u';

	public static function tokens( string $passage ): ?array {
		if ( ! mb_check_encoding( $passage, 'UTF-8' ) ) {
			return null;
		}
		$passage  = str_replace( array( "\r\n", "\r" ), "\n", self::decode( $passage ) );
		$segments = array();
		$offset   = 0;
		if ( false !== preg_match_all( self::MARK, $passage, $found, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $found[0] as $i => $whole ) {
				$segments[] = array( substr( $passage, $offset, $whole[1] - $offset ), false );
				$segments[] = array( $found[1][ $i ][0], true );
				$offset     = $whole[1] + strlen( $whole[0] );
			}
		}
		$segments[] = array( substr( $passage, $offset ), false );
		$parts      = array( '' );
		$marked     = array();
		foreach ( $segments as $segment ) {
			$pieces = preg_split( self::WORD, $segment[0], -1, PREG_SPLIT_DELIM_CAPTURE );
			$pieces = false === $pieces ? array( $segment[0] ) : $pieces;
			foreach ( $pieces as $k => $piece ) {
				if ( 1 === $k % 2 ) {
					if ( $segment[1] ) {
						$marked[] = intdiv( count( $parts ), 2 );
					}
					$parts[] = $piece;
					$parts[] = '';
				} else {
					$parts[ count( $parts ) - 1 ] .= $piece;
				}
			}
		}
		return array(
			'parts'  => $parts,
			'marked' => $marked,
		);
	}

	public static function decode( string $passage ): string {
		$named = array(
			'amp'  => '&',
			'lt'   => '<',
			'gt'   => '>',
			'quot' => '"',
			'apos' => "'",
			'nbsp' => "\u{00A0}",
		);
		return (string) preg_replace_callback(
			'/&(#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6}|amp|lt|gt|quot|apos|nbsp);/',
			static function ( array $m ) use ( $named ): string {
				if ( '#' !== $m[1][0] ) {
					return $named[ $m[1] ];
				}
				$code = 'x' === strtolower( $m[1][1] ) ? hexdec( substr( $m[1], 2 ) ) : (int) substr( $m[1], 1 );
				$char = $code > 0 && $code <= 0x10FFFF && ( $code < 0xD800 || $code > 0xDFFF ) ? mb_chr( (int) $code, 'UTF-8' ) : false;
				return false === $char ? $m[0] : $char;
			},
			$passage
		);
	}

	public static function count( array $parts ): int {
		return intdiv( count( $parts ), 2 );
	}

	public static function clean_parts( $parts ): array {
		if ( ! is_array( $parts ) ) {
			return array();
		}
		$out = array();
		foreach ( array_values( $parts ) as $part ) {
			if ( ! is_string( $part ) ) {
				return array();
			}
			$out[] = $part;
		}
		return count( $out ) >= 3 && 1 === count( $out ) % 2 ? $out : array();
	}

	public static function indexes( $value, int $count ): ?array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $i ) {
			if ( is_string( $i ) && 1 === preg_match( '/^\d{1,4}$/', $i ) ) {
				$i = (int) $i;
			}
			if ( is_float( $i ) && floor( $i ) === $i ) {
				$i = (int) $i;
			}
			if ( ! is_int( $i ) || $i < 0 || $i >= $count ) {
				return null;
			}
			$out[ $i ] = $i;
		}
		ksort( $out );
		return array_values( $out );
	}
}
