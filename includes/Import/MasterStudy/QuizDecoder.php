<?php

namespace RoosterLMS\Import\MasterStudy;

defined( 'ABSPATH' ) || exit;

final class QuizDecoder {

	public const MARKERS = array( '[stm_lms_item_match]', '[stm_lms_image_match]', '[stm_lms_keywords]', '[stm_lms_sortable]' );

	public const SEP = '[stm_lms_sep]';

	private const MAX_PIECES = 64;

	public static function key( string $text ): string {
		$text = html_entity_decode( GreekEntities::decode( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( str_replace( '\\', '', $text ) );
	}

	private const TRUE_WORDS  = array( 'true', 'σωστό', 'σωστο', 'αληθές', 'αληθες', 'αληθής', 'ναι', 'yes', 'correct' );
	private const FALSE_WORDS = array( 'false', 'λάθος', 'λαθος', 'ψευδές', 'ψευδες', 'ψευδής', 'όχι', 'οχι', 'no', 'wrong', 'incorrect' );

	public static function loose( string $key ): string {
		$key = (string) preg_replace( '/^\(?[\p{L}\d]{1,2}[.)]\s+/u', '', trim( $key ) );
		$key = (string) preg_replace( '/\s+/u', ' ', $key );
		return mb_strtolower( trim( $key ), 'UTF-8' );
	}

	public static function keys( string $text ): array {
		$once  = rawurldecode( $text );
		$twice = str_contains( $once, '%' ) ? rawurldecode( $once ) : $once;
		return array_values( array_filter( array_unique( array( self::key( $text ), self::key( $once ), self::key( $twice ) ) ), static fn( string $k ): bool => '' !== $k ) );
	}

	public static function unmark( string $stored ): string {
		return str_replace( self::MARKERS, '', $stored );
	}

	public static function single( string $stored, array $labels ): ?int {
		$stored = self::unmark( $stored );
		$keys   = self::keys( $stored );
		foreach ( $keys as $key ) {
			foreach ( array_values( $labels ) as $index => $label ) {
				if ( self::key( (string) $label ) === $key ) {
					return $index;
				}
			}
		}
		$loose = array_map( static fn( $label ): string => self::loose( self::key( (string) $label ) ), array_values( $labels ) );
		foreach ( $keys as $key ) {
			$hits = array_keys( $loose, self::loose( $key ), true );
			if ( 1 === count( $hits ) && '' !== self::loose( $key ) ) {
				return (int) $hits[0];
			}
		}
		if ( 2 === count( $loose ) ) {
			$true  = array_values( array_filter( array_keys( $loose ), static fn( int $i ): bool => in_array( $loose[ $i ], self::TRUE_WORDS, true ) ) );
			$false = array_values( array_filter( array_keys( $loose ), static fn( int $i ): bool => in_array( $loose[ $i ], self::FALSE_WORDS, true ) ) );
			if ( 1 === count( $true ) && 1 === count( $false ) ) {
				foreach ( $keys as $key ) {
					if ( in_array( self::loose( $key ), self::TRUE_WORDS, true ) ) {
						return $true[0];
					}
					if ( in_array( self::loose( $key ), self::FALSE_WORDS, true ) ) {
						return $false[0];
					}
				}
			}
		}
		return null;
	}

	public static function multiple( string $stored, array $labels ): ?array {
		if ( '' === trim( $stored ) ) {
			return array();
		}
		$pieces = explode( ',', $stored );
		if ( count( $pieces ) > self::MAX_PIECES ) {
			return null;
		}
		$keys = array();
		foreach ( array_values( $labels ) as $index => $label ) {
			$keys[ $index ] = self::key( (string) $label );
		}
		$memo  = array();
		$exact = self::walk( $pieces, 0, $keys, array(), $memo );
		if ( null !== $exact ) {
			return $exact;
		}
		$loose = array_map( array( self::class, 'loose' ), $keys );
		if ( count( array_unique( $loose ) ) !== count( $loose ) ) {
			return null;
		}
		$memo = array();
		return self::walk( $pieces, 0, $loose, array(), $memo, true );
	}

	public static function near( string $piece, array $labels ): ?int {
		$folded = array();
		foreach ( array_values( $labels ) as $i => $label ) {
			$folded[ $i ] = self::folded( (string) $label );
		}
		foreach ( self::keys( self::unmark( $piece ) ) as $key ) {
			$f = self::folded( $key );
			if ( '' === $f ) {
				continue;
			}
			$equal = array_keys( $folded, $f, true );
			if ( 1 === count( $equal ) ) {
				return (int) $equal[0];
			}
			$prefix = array();
			foreach ( $folded as $i => $fl ) {
				if ( mb_strlen( $f ) >= 8 && mb_strlen( $fl ) >= 8 && ( str_starts_with( $fl, $f ) || str_starts_with( $f, $fl ) ) ) {
					$prefix[] = $i;
				}
			}
			if ( 1 === count( $prefix ) ) {
				return (int) $prefix[0];
			}
			$scores = array();
			foreach ( $folded as $i => $fl ) {
				if ( '' === $fl || min( mb_strlen( $f ), mb_strlen( $fl ) ) / max( mb_strlen( $f ), mb_strlen( $fl ) ) < 0.75 ) {
					continue;
				}
				similar_text( $f, $fl, $percent );
				$scores[ $i ] = (float) $percent;
			}
			arsort( $scores );
			$ids = array_keys( $scores );
			if ( isset( $ids[0] ) && $scores[ $ids[0] ] >= 85.0 && ( ! isset( $ids[1] ) || $scores[ $ids[0] ] - $scores[ $ids[1] ] >= 10.0 ) ) {
				return (int) $ids[0];
			}
		}
		return null;
	}

	public static function near_multiple( string $stored, array $labels ): ?array {
		$stored = self::unmark( $stored );
		$pieces = array_filter( explode( ',', $stored ), static fn( string $p ): bool => '' !== trim( $p ) );
		if ( array() === $pieces || count( $pieces ) > self::MAX_PIECES ) {
			return null;
		}
		$out = array();
		foreach ( $pieces as $piece ) {
			$index = self::near( $piece, $labels );
			if ( null === $index || isset( $out[ $index ] ) ) {
				return null;
			}
			$out[ $index ] = $index;
		}
		sort( $out );
		return array_values( $out );
	}

	private static function folded( string $text ): string {
		$text = \RoosterLMS\Assessment\Normaliser::fold( self::loose( self::key( $text ) ), true, true );
		return trim( (string) preg_replace( '/[\s.,;:!·]+$/u', '', $text ) );
	}

	public static function gaps( string $stored, int $count ): ?array {
		if ( $count <= 0 ) {
			return null;
		}
		$stored = self::unmark( $stored );
		$parts  = str_contains( $stored, self::SEP ) ? explode( self::SEP, $stored ) : explode( ',', $stored );
		if ( count( $parts ) !== $count ) {
			return null;
		}
		return array_values( array_map( static fn( string $part ): string => trim( $part ), $parts ) );
	}

	public static function sequence( string $stored, array $labels ): ?array {
		$stored = self::unmark( $stored );
		if ( ! str_contains( $stored, self::SEP ) ) {
			return null;
		}
		$keys = array();
		foreach ( array_values( $labels ) as $index => $label ) {
			$keys[ $index ] = self::key( (string) $label );
		}
		$out = array();
		foreach ( explode( self::SEP, $stored ) as $part ) {
			$key   = self::key( rawurldecode( $part ) );
			$found = null;
			foreach ( $keys as $index => $label ) {
				if ( $label === $key && ! in_array( $index, $out, true ) ) {
					$found = $index;
					break;
				}
			}
			if ( null === $found ) {
				return null;
			}
			$out[] = $found;
		}
		return count( $out ) === count( $keys ) ? $out : null;
	}

	public static function pairs( string $stored, array $lefts, array $rights, string $order = '' ): ?array {
		if ( ! str_contains( $stored, '[stm_lms_item_match]' ) && ! str_contains( $stored, '[stm_lms_image_match]' ) && ! str_contains( $stored, self::SEP ) ) {
			return null;
		}
		$lefts  = array_values( array_map( 'strval', $lefts ) );
		$rights = array_values( array_map( 'strval', $rights ) );
		$pieces = explode( self::SEP, self::unmark( $stored ) );
		if ( count( $pieces ) > count( $lefts ) ) {
			return null;
		}
		$shown = self::shown_order( $lefts, $order );
		$keys  = array();
		foreach ( $rights as $index => $label ) {
			$keys[ $index ] = self::match_key( $label );
		}
		$out = array_fill_keys( array_keys( $lefts ), null );
		foreach ( $pieces as $i => $piece ) {
			$left = $shown[ $i ] ?? null;
			$key  = self::match_key( rawurldecode( htmlspecialchars_decode( $piece ) ) );
			if ( null === $left || '' === $key ) {
				continue;
			}
			$found        = array_search( $key, $keys, true );
			$out[ $left ] = false === $found ? null : (int) $found;
		}
		return $out;
	}

	private static function shown_order( array $lefts, string $order ): array {
		$order = trim( wp_unslash( $order ) );
		$list  = array();
		if ( '' !== $order ) {
			$json = json_decode( $order, true );
			$list = is_array( $json ) ? array_map( 'strval', array_filter( $json, 'is_scalar' ) ) : array_map( 'trim', explode( ',', $order ) );
			if ( count( $list ) > count( $lefts ) ) {
				$list = array();
			}
		}
		$left_keys = array();
		foreach ( $lefts as $index => $label ) {
			$left_keys[ $index ] = self::key( $label );
		}
		$out = array();
		foreach ( $list as $text ) {
			foreach ( $left_keys as $index => $key ) {
				if ( self::key( (string) $text ) === $key && ! in_array( $index, $out, true ) ) {
					$out[] = $index;
					break;
				}
			}
		}
		foreach ( array_keys( $lefts ) as $index ) {
			if ( ! in_array( $index, $out, true ) ) {
				$out[] = $index;
			}
		}
		return $out;
	}

	private static function match_key( string $text ): string {
		return (string) preg_replace( '/^\(|\)$/u', '', mb_strtolower( self::key( $text ) ) );
	}

	public static function text( string $stored ): string {
		$stored = self::unmark( $stored );
		$parts  = explode( self::SEP, $stored );
		return trim( (string) $parts[0] );
	}

	private static function walk( array $pieces, int $i, array $keys, array $used, array &$memo, bool $loose = false ): ?array {
		$n = count( $pieces );
		if ( $i >= $n ) {
			return array();
		}
		$taken = array_keys( $used );
		sort( $taken );
		$state = $i . '|' . implode( ',', $taken );
		if ( isset( $memo[ $state ] ) ) {
			return null;
		}
		for ( $j = $i; $j < $n; $j++ ) {
			$joined = implode( ',', array_slice( $pieces, $i, $j - $i + 1 ) );
			foreach ( self::keys( $joined ) as $key ) {
				$key = $loose ? self::loose( $key ) : $key;
				foreach ( $keys as $index => $label ) {
					if ( $label !== $key || isset( $used[ $index ] ) ) {
						continue;
					}
					$rest = self::walk( $pieces, $j + 1, $keys, $used + array( $index => true ), $memo, $loose );
					if ( null !== $rest ) {
						return array_merge( array( $index ), $rest );
					}
				}
			}
		}
		$memo[ $state ] = true;
		return null;
	}
}
