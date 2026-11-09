<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Greeting {

	private const VOWELS = 'αεηιουωάέήίόύώϊϋΐΰ';

	private const ACCENTED = 'άέήίόύώΐΰ';

	public static function hello( string $first ): string {
		$name = self::name( $first );
		/* translators: %s: the recipient's first name (in Greek: the vocative, «Γεια σας %s,»). */
		return '' !== $name ? sprintf( __( 'Hello %s,', 'rooster-lms' ), $name ) : __( 'Hello,', 'rooster-lms' );
	}

	public static function name( string $first, string $lang = '' ): string {
		$first = trim( $first );
		if ( '' === $first ) {
			return '';
		}
		$lang = '' !== $lang ? $lang : (string) get_locale();
		return str_starts_with( strtolower( $lang ), 'el' ) ? self::vocative( $first ) : $first;
	}

	public static function vocative( string $name ): string {
		$name = trim( $name );
		if ( '' === $name || 1 !== preg_match( '/\p{Greek}/u', $name ) ) {
			return $name;
		}
		$words = preg_split( '/(\s+|-)/u', $name, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( is_array( $words ) ? $words : array( $name ) as $word ) {
			if ( '' === trim( $word ) || '-' === $word ) {
				$out .= $word;
				continue;
			}
			$one = self::word( $word );
			if ( '' === $one ) {
				return '';
			}
			$out .= $one;
		}
		return $out;
	}

	private static function word( string $word ): string {
		if ( 1 !== preg_match( '/\p{Greek}/u', $word ) ) {
			return $word;
		}
		$low = mb_strtolower( $word, 'UTF-8' );
		if ( ! str_ends_with( $low, 'ς' ) && ! str_ends_with( $low, 'σ' ) ) {
			return $word;
		}
		$stem = mb_substr( $word, 0, -1, 'UTF-8' );
		if ( 1 === preg_match( '/ο[υύ][ςσ]$/u', $low ) ) {
			return $word;
		}
		if ( 1 === preg_match( '/[αάηή][ςσ]$/u', $low ) ) {
			return $stem;
		}
		if ( 1 !== preg_match( '/[οό][ςσ]$/u', $low ) ) {
			return '';
		}
		preg_match_all( '/[' . self::VOWELS . ']+/u', $low, $m );
		$groups = $m[0];
		$n      = count( $groups );
		$stress = -1;
		foreach ( $groups as $i => $group ) {
			if ( 1 === preg_match( '/[' . self::ACCENTED . ']/u', $group ) ) {
				$stress = $i;
			}
		}
		if ( -1 === $stress ) {
			return $n <= 2 ? $stem : '';
		}
		return $stress >= $n - 2 ? $stem : '';
	}
}
