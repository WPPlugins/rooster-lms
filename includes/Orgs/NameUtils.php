<?php

namespace RoosterLMS\Orgs;

defined( 'ABSPATH' ) || exit;

final class NameUtils {

	public const NAME_REGEX = '/^[\p{L}\p{N}\s\-\'_.]+$/u';

	public const EMAIL_REGEX = '/^[A-Za-z0-9._+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+$/';

	private const CHAR_MAP = array(
		'α' => 'a',
		'ά' => 'a',
		'Α' => 'A',
		'Ά' => 'A',
		'β' => 'v',
		'Β' => 'V',
		'γ' => 'g',
		'Γ' => 'G',
		'δ' => 'd',
		'Δ' => 'D',
		'ε' => 'e',
		'έ' => 'e',
		'Ε' => 'E',
		'Έ' => 'E',
		'ζ' => 'z',
		'Ζ' => 'Z',
		'η' => 'i',
		'ή' => 'i',
		'Η' => 'I',
		'Ή' => 'I',
		'θ' => 'th',
		'Θ' => 'Th',
		'ι' => 'i',
		'ί' => 'i',
		'ϊ' => 'i',
		'ΐ' => 'i',
		'Ι' => 'I',
		'Ί' => 'I',
		'Ϊ' => 'I',
		'κ' => 'k',
		'Κ' => 'K',
		'λ' => 'l',
		'Λ' => 'L',
		'μ' => 'm',
		'Μ' => 'M',
		'ν' => 'n',
		'Ν' => 'N',
		'ξ' => 'x',
		'Ξ' => 'X',
		'ο' => 'o',
		'ό' => 'o',
		'Ο' => 'O',
		'Ό' => 'O',
		'π' => 'p',
		'Π' => 'P',
		'ρ' => 'r',
		'Ρ' => 'R',
		'σ' => 's',
		'ς' => 's',
		'Σ' => 'S',
		'τ' => 't',
		'Τ' => 'T',
		'υ' => 'y',
		'ύ' => 'y',
		'ϋ' => 'y',
		'ΰ' => 'y',
		'Υ' => 'Y',
		'Ύ' => 'Y',
		'Ϋ' => 'Y',
		'φ' => 'f',
		'Φ' => 'F',
		'χ' => 'ch',
		'Χ' => 'Ch',
		'ψ' => 'ps',
		'Ψ' => 'Ps',
		'ω' => 'o',
		'ώ' => 'o',
		'Ω' => 'O',
		'Ώ' => 'O',
	);

	private const DIGRAPHS = array(
		'μπ' => 'b',
		'Μπ' => 'B',
		'ΜΠ' => 'B',
		'ντ' => 'd',
		'Ντ' => 'D',
		'ΝΤ' => 'D',
		'γκ' => 'g',
		'Γκ' => 'G',
		'ΓΚ' => 'G',
	);

	public static function is_valid_name( string $value ): bool {
		return '' !== $value && 1 === preg_match( self::NAME_REGEX, $value );
	}

	public static function is_valid_email( string $value ): bool {
		$value = trim( $value );
		if ( '' === $value || strlen( $value ) > 254 || 1 !== substr_count( $value, '@' ) ) {
			return false;
		}
		return 1 === preg_match( self::EMAIL_REGEX, $value );
	}

	public static function transliterate( string $greek ): string {
		if ( '' === $greek ) {
			return '';
		}
		$value = (string) preg_replace_callback(
			'/(^|\s|-)(μπ|Μπ|ΜΠ|ντ|Ντ|ΝΤ|γκ|Γκ|ΓΚ)/u',
			static fn( array $m ): string => $m[1] . ( self::DIGRAPHS[ $m[2] ] ?? $m[2] ),
			$greek
		);
		$value = strtr( $value, self::CHAR_MAP );
		if ( 1 === preg_match( '/[^\x00-\x7F]/', $value ) ) {
			$value = remove_accents( $value );
		}
		return $value;
	}

	public static function username( string $email, string $first = '', string $last = '' ): string {
		$candidate = sanitize_user( strtolower( trim( $email ) ), true );
		if ( '' === $candidate ) {
			$parts     = array_filter( array( self::transliterate( trim( $first ) ), self::transliterate( trim( $last ) ) ), static fn( string $p ): bool => '' !== $p );
			$candidate = sanitize_user( strtolower( (string) preg_replace( '/\s+/', '.', implode( '.', $parts ) ) ), true );
		}
		if ( '' === $candidate ) {
			return 'user_' . strtolower( wp_generate_password( 8, false ) );
		}
		$base = $candidate;
		$i    = 2;
		while ( username_exists( $candidate ) ) {
			if ( $i > 99 ) {
				return $base . '_' . strtolower( wp_generate_password( 4, false ) );
			}
			$candidate = $base . $i;
			++$i;
		}
		return $candidate;
	}
}
