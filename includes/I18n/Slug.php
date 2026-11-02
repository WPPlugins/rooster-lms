<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Slug {

	public const MAX = 40;

	private const GREEK = array(
		'α' => 'a',
		'β' => 'v',
		'γ' => 'g',
		'δ' => 'd',
		'ε' => 'e',
		'ζ' => 'z',
		'η' => 'i',
		'θ' => 'th',
		'ι' => 'i',
		'κ' => 'k',
		'λ' => 'l',
		'μ' => 'm',
		'ν' => 'n',
		'ξ' => 'x',
		'ο' => 'o',
		'π' => 'p',
		'ρ' => 'r',
		'σ' => 's',
		'ς' => 's',
		'τ' => 't',
		'υ' => 'y',
		'φ' => 'f',
		'χ' => 'ch',
		'ψ' => 'ps',
		'ω' => 'o',
		'ϊ' => 'i',
		'ϋ' => 'y',
	);

	private const TONOS = array(
		'ά' => 'α',
		'έ' => 'ε',
		'ή' => 'η',
		'ί' => 'ι',
		'ό' => 'ο',
		'ύ' => 'υ',
		'ώ' => 'ω',
		'ΐ' => 'ϊ',
		'ΰ' => 'ϋ',
	);

	private const VOICED = 'αεηιουωάέήίόύώϊϋΐΰβγδζλμνρ';

	public static function from_name( string $name, int $max = self::MAX, string $separator = '_' ): string {
		$separator = '-' === $separator ? '-' : '_';
		$text      = self::transliterate( wp_strip_all_tags( $name ) );
		$text      = strtolower( remove_accents( $text, 'en_US' ) );
		$text      = trim( (string) preg_replace( '/[^a-z0-9]+/', $separator, $text ), $separator );
		return self::cut( $text, max( 1, $max ), $separator );
	}

	public static function clean( string $slug, int $max = self::MAX, string $separator = '_' ): string {
		return self::from_name( $slug, $max, $separator );
	}

	public static function unique( string $slug, $taken, int $max = self::MAX, string $separator = '_' ): string {
		if ( '' === $slug ) {
			return '';
		}
		$separator = '-' === $separator ? '-' : '_';
		$is_taken  = is_callable( $taken )
			? static fn( string $s ): bool => (bool) call_user_func( $taken, $s )
			: static fn( string $s ): bool => in_array( $s, array_map( 'strval', (array) $taken ), true );
		if ( ! $is_taken( $slug ) ) {
			return $slug;
		}
		for ( $n = 2; $n < 10000; $n++ ) {
			$suffix    = $separator . $n;
			$base      = rtrim( substr( $slug, 0, max( 1, $max - strlen( $suffix ) ) ), $separator );
			$candidate = $base . $suffix;
			if ( ! $is_taken( $candidate ) ) {
				return $candidate;
			}
		}
		return $slug . $separator . bin2hex( random_bytes( 3 ) );
	}

	public static function follows( string $slug, string $previous_name, int $max = self::MAX, string $separator = '_' ): bool {
		return '' === $slug || self::is_form_of( $slug, self::from_name( $previous_name, $max, $separator ), $max, $separator );
	}

	public static function is_form_of( string $slug, string $base, int $max = self::MAX, string $separator = '_' ): bool {
		if ( '' === $base || '' === $slug ) {
			return false;
		}
		if ( $slug === $base ) {
			return true;
		}
		$separator = '-' === $separator ? '-' : '_';
		if ( 1 !== preg_match( '/^.+' . preg_quote( $separator, '/' ) . '([0-9]+)$/', $slug, $match ) ) {
			return false;
		}
		$suffix = $separator . $match[1];
		return rtrim( substr( $base, 0, max( 1, $max - strlen( $suffix ) ) ), $separator ) . $suffix === $slug;
	}

	public static function transliterate( string $text ): string {
		$text = mb_strtolower( $text, 'UTF-8' );
		if ( 1 !== preg_match( '/[\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}]/u', $text ) ) {
			return $text;
		}
		if ( 1 === preg_match( '/[\x{1F00}-\x{1FFF}]/u', $text ) && class_exists( \Normalizer::class ) ) {
			$normal = \Normalizer::normalize( $text, \Normalizer::FORM_D );
			$text   = is_string( $normal ) ? (string) \Normalizer::normalize( (string) preg_replace( '/[\x{0300}-\x{0307}\x{0309}-\x{036F}]/u', '', $normal ), \Normalizer::FORM_C ) : $text;
		}
		$chars = mb_str_split( $text, 1, 'UTF-8' );
		$count = count( $chars );
		$out   = '';
		for ( $i = 0; $i < $count; $i++ ) {
			$c    = $chars[ $i ];
			$next = $chars[ $i + 1 ] ?? '';
			if ( in_array( $c, array( 'α', 'ε', 'η' ), true ) && in_array( $next, array( 'υ', 'ύ' ), true ) ) {
				$after = $chars[ $i + 2 ] ?? '';
				$out  .= self::GREEK[ $c ] . ( '' !== $after && false !== mb_strpos( self::VOICED, $after, 0, 'UTF-8' ) ? 'v' : 'f' );
				++$i;
				continue;
			}
			if ( 'ο' === $c && in_array( $next, array( 'υ', 'ύ' ), true ) ) {
				$out .= 'ou';
				++$i;
				continue;
			}
			if ( 'γ' === $c && in_array( $next, array( 'γ', 'ξ', 'χ' ), true ) ) {
				$out .= 'n';
				continue;
			}
			if ( 'μ' === $c && 'π' === $next && ( 0 === $i || 1 !== preg_match( '/^\p{L}$/u', $chars[ $i - 1 ] ) ) ) {
				$out .= 'b';
				++$i;
				continue;
			}
			$base = self::TONOS[ $c ] ?? $c;
			$out .= self::GREEK[ $base ] ?? $c;
		}
		return $out;
	}

	private static function cut( string $slug, int $max, string $separator ): string {
		if ( strlen( $slug ) <= $max ) {
			return $slug;
		}
		$cut  = substr( $slug, 0, $max );
		$at   = strrpos( $cut, $separator );
		$next = $slug[ $max ] ?? $separator;
		if ( false !== $at && $at >= (int) floor( $max / 2 ) && $next !== $separator ) {
			$cut = substr( $cut, 0, $at );
		}
		return rtrim( $cut, $separator );
	}
}
