<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class Normaliser {

	private const GREEK_ONLY = 'γδθλξπσφψω';

	private const G2L = array(
		'α' => 'a',
		'β' => 'b',
		'ε' => 'e',
		'ζ' => 'z',
		'η' => 'h',
		'ι' => 'i',
		'κ' => 'k',
		'μ' => 'm',
		'ν' => 'n',
		'ο' => 'o',
		'ρ' => 'p',
		'τ' => 't',
		'υ' => 'y',
		'χ' => 'x',
	);

	private const ACCENTS = array(
		'ά' => 'α',
		'έ' => 'ε',
		'ή' => 'η',
		'ί' => 'ι',
		'ό' => 'ο',
		'ύ' => 'υ',
		'ώ' => 'ω',
		'ϊ' => 'ι',
		'ϋ' => 'υ',
		'ΐ' => 'ι',
		'ΰ' => 'υ',
		'á' => 'a',
		'à' => 'a',
		'â' => 'a',
		'ä' => 'a',
		'ã' => 'a',
		'å' => 'a',
		'é' => 'e',
		'è' => 'e',
		'ê' => 'e',
		'ë' => 'e',
		'í' => 'i',
		'ì' => 'i',
		'î' => 'i',
		'ï' => 'i',
		'ó' => 'o',
		'ò' => 'o',
		'ô' => 'o',
		'ö' => 'o',
		'õ' => 'o',
		'ú' => 'u',
		'ù' => 'u',
		'û' => 'u',
		'ü' => 'u',
		'ñ' => 'n',
		'ç' => 'c',
		'ý' => 'y',
		'ÿ' => 'y',
	);

	private const COMBINING = array(
		0x0301 => array(
			'α' => 'ά',
			'ε' => 'έ',
			'η' => 'ή',
			'ι' => 'ί',
			'ο' => 'ό',
			'υ' => 'ύ',
			'ω' => 'ώ',
			'Α' => 'Ά',
			'Ε' => 'Έ',
			'Η' => 'Ή',
			'Ι' => 'Ί',
			'Ο' => 'Ό',
			'Υ' => 'Ύ',
			'Ω' => 'Ώ',
			'ϊ' => 'ΐ',
			'ϋ' => 'ΰ',
			'a' => 'á',
			'e' => 'é',
			'i' => 'í',
			'o' => 'ó',
			'u' => 'ú',
			'y' => 'ý',
			'A' => 'Á',
			'E' => 'É',
			'I' => 'Í',
			'O' => 'Ó',
			'U' => 'Ú',
			'Y' => 'Ý',
		),
		0x0300 => array(
			'a' => 'à',
			'e' => 'è',
			'i' => 'ì',
			'o' => 'ò',
			'u' => 'ù',
			'A' => 'À',
			'E' => 'È',
			'I' => 'Ì',
			'O' => 'Ò',
			'U' => 'Ù',
		),
		0x0302 => array(
			'a' => 'â',
			'e' => 'ê',
			'i' => 'î',
			'o' => 'ô',
			'u' => 'û',
			'A' => 'Â',
			'E' => 'Ê',
			'I' => 'Î',
			'O' => 'Ô',
			'U' => 'Û',
		),
		0x0303 => array(
			'a' => 'ã',
			'o' => 'õ',
			'n' => 'ñ',
			'A' => 'Ã',
			'O' => 'Õ',
			'N' => 'Ñ',
		),
		0x0308 => array(
			'ι' => 'ϊ',
			'υ' => 'ϋ',
			'Ι' => 'Ϊ',
			'Υ' => 'Ϋ',
			'ί' => 'ΐ',
			'ύ' => 'ΰ',
			'a' => 'ä',
			'e' => 'ë',
			'i' => 'ï',
			'o' => 'ö',
			'u' => 'ü',
			'y' => 'ÿ',
			'A' => 'Ä',
			'E' => 'Ë',
			'I' => 'Ï',
			'O' => 'Ö',
			'U' => 'Ü',
		),
		0x0327 => array(
			'c' => 'ç',
			'C' => 'Ç',
		),
	);

	private static ?bool $intl = null;

	public static function fold( string $value, bool $fold_accents = false, bool $homoglyphs = true ): string {
		if ( '' === $value ) {
			return '';
		}
		$value = self::nfc( $value );
		$value = mb_strtolower( $value, 'UTF-8' );
		$value = strtr( $value, array( 'ς' => 'σ' ) );
		if ( $fold_accents ) {
			$value = strtr( $value, self::ACCENTS );
			$value = (string) preg_replace( '/[\x{0300}-\x{036F}]/u', '', $value );
		}
		$value = trim( (string) preg_replace( '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u', ' ', $value ) );
		if ( '' === $value || ! $homoglyphs ) {
			return $value;
		}
		$l2g    = array_flip( self::G2L );
		$tokens = explode( ' ', $value );
		foreach ( $tokens as $i => $token ) {
			$tokens[ $i ] = 1 === preg_match( '/[' . self::GREEK_ONLY . ']/u', $token ) ? strtr( $token, $l2g ) : strtr( $token, self::G2L );
		}
		return implode( ' ', $tokens );
	}

	public static function equivalent( string $answer, string $key, FoldOptions $o ): bool {
		if ( '' === self::fold( $answer, true, false ) || '' === self::fold( $key, true, false ) ) {
			return false;
		}
		if ( self::fold( $answer, false, $o->homoglyphs ) === self::fold( $key, false, $o->homoglyphs ) ) {
			return true;
		}
		$accents = AccentFold::ALWAYS === $o->accents
			|| ( AccentFold::CAPS === $o->accents && ( self::is_caps( $answer ) || self::is_caps( $key ) ) );
		return $accents && self::fold( $answer, true, $o->homoglyphs ) === self::fold( $key, true, $o->homoglyphs );
	}

	public static function matches_any( string $answer, array $keys, FoldOptions $o ): bool {
		foreach ( $keys as $key ) {
			if ( is_string( $key ) && self::equivalent( $answer, $key, $o ) ) {
				return true;
			}
		}
		return false;
	}

	public static function number( string $value ): ?float {
		$value = trim( (string) preg_replace( '/^[\s\x{00A0}\x{2000}-\x{200B}\x{202F}]+|[\s\x{00A0}\x{2000}-\x{200B}\x{202F}]+$/u', '', $value ) );
		$value = str_replace( "\u{2212}", '-', $value );
		if ( 1 !== preg_match( '/^[+-]?\d+(?:[.,]\d+)?$/', $value ) ) {
			return null;
		}
		return (float) str_replace( ',', '.', $value );
	}

	public static function within( string $answer, float $value, float $tolerance ): bool {
		$n = self::number( $answer );
		return null !== $n && abs( $n - $value ) <= max( 0.0, $tolerance ) + 1e-9;
	}

	public static function collisions( array $texts, FoldOptions $o ): array {
		$unique = array();
		foreach ( $texts as $text ) {
			if ( is_string( $text ) && '' !== trim( $text ) && ! in_array( $text, $unique, true ) ) {
				$unique[] = $text;
			}
		}
		$out   = array();
		$count = count( $unique );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( self::equivalent( $unique[ $i ], $unique[ $j ], $o ) ) {
					$out[] = array( $unique[ $i ], $unique[ $j ] );
				}
			}
		}
		return $out;
	}

	public static function is_caps( string $s ): bool {
		if ( self::is_greek_caps( $s ) ) {
			return true;
		}
		$s = self::nfc( $s );
		return 1 === preg_match( '/\p{Lu}/u', $s ) && 1 !== preg_match( '/\p{Ll}/u', $s );
	}

	public static function is_greek_caps( string $s ): bool {
		$s = self::nfc( $s );
		return 1 === preg_match( '/[\x{0391}-\x{03A9}\x{0386}\x{0388}-\x{038F}]/u', $s )
			&& 1 !== preg_match( '/[\x{03AC}-\x{03CE}]/u', $s );
	}

	public static function force_intl( ?bool $intl ): void {
		self::$intl = $intl;
	}

	private static function nfc( string $value ): string {
		$intl = null === self::$intl ? class_exists( \Normalizer::class ) : ( self::$intl && class_exists( \Normalizer::class ) );
		if ( $intl ) {
			$n = \Normalizer::normalize( $value, \Normalizer::FORM_C );
			return is_string( $n ) && '' !== $n ? $n : $value;
		}
		if ( 1 !== preg_match( '/[\x{0300}-\x{036F}]/u', $value ) ) {
			return $value;
		}
		$chars = preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $chars ) {
			return $value;
		}
		$out = array();
		foreach ( $chars as $char ) {
			$code = mb_ord( $char, 'UTF-8' );
			$last = array() === $out ? null : $out[ count( $out ) - 1 ];
			if ( isset( self::COMBINING[ $code ] ) && null !== $last && isset( self::COMBINING[ $code ][ $last ] ) ) {
				$out[ count( $out ) - 1 ] = self::COMBINING[ $code ][ $last ];
				continue;
			}
			$out[] = $char;
		}
		return implode( '', $out );
	}
}
