<?php

namespace RoosterLMS\Import\Amelia;

use RoosterLMS\I18n\Fold;

defined( 'ABSPATH' ) || exit;

final class Grouping {

	public const MONTHS = array(
		'ιανουαριου',
		'φεβρουαριου',
		'μαρτιου',
		'απριλιου',
		'μαιου',
		'ιουνιου',
		'ιουλιου',
		'αυγουστου',
		'σεπτεμβριου',
		'οκτωβριου',
		'νοεμβριου',
		'δεκεμβριου',
		'ιανουαριοσ',
		'φεβρουαριοσ',
		'μαρτιοσ',
		'απριλιοσ',
		'μαιοσ',
		'μαη',
		'ιουνιοσ',
		'ιουλιοσ',
		'αυγουστοσ',
		'σεπτεμβριοσ',
		'οκτωβριοσ',
		'νοεμβριοσ',
		'δεκεμβριοσ',
		'january',
		'february',
		'march',
		'april',
		'may',
		'june',
		'july',
		'august',
		'september',
		'october',
		'november',
		'december',
	);

	public const FILLERS = array( 'μηνοσ', 'μηνα', 'του', 'τον', 'month', 'of', 'for', 'in' );

	public const PART_WORDS = array( 'δοση', 'δοσεισ', 'μεροσ', 'part', 'instalment', 'installment' );

	public const PAY_ONCE = array(
		array( 'εφ', 'απαξ', 'πληρωμη' ),
		array( 'εφ', 'απαξ' ),
		array( 'εφαπαξ', 'πληρωμη' ),
		array( 'εφαπαξ' ),
		array( 'pay', 'once' ),
		array( 'full', 'payment' ),
		array( 'one', 'payment' ),
		array( 'paid', 'in', 'full' ),
	);

	private const LOOKALIKES = array(
		'A' => 'Α',
		'B' => 'Β',
		'E' => 'Ε',
		'Z' => 'Ζ',
		'H' => 'Η',
		'I' => 'Ι',
		'K' => 'Κ',
		'M' => 'Μ',
		'N' => 'Ν',
		'O' => 'Ο',
		'P' => 'Ρ',
		'T' => 'Τ',
		'Y' => 'Υ',
		'X' => 'Χ',
		'o' => 'ο',
	);

	public static function words( string $title ): array {
		$title = str_replace( "\u{00A0}", ' ', $title );
		$parts = preg_split( '/\s+/u', trim( $title ) );
		return array_values( array_filter( is_array( $parts ) ? $parts : array(), static fn( string $w ): bool => '' !== $w ) );
	}

	public static function clean( string $title ): string {
		return implode( ' ', self::words( $title ) );
	}

	public static function fold_word( string $word ): string {
		if ( preg_match( '/\p{Greek}/u', $word ) ) {
			$word = strtr( $word, self::LOOKALIKES );
		}
		return str_replace( ' ', '', Fold::fold( $word ) );
	}

	public static function key( array $words ): string {
		return implode( ' ', array_values( array_filter( array_map( array( self::class, 'fold_word' ), $words ), static fn( string $w ): bool => '' !== $w ) ) );
	}

	public static function month_base( string $title, array $extra = array() ): ?array {
		$words  = self::words( $title );
		$folded = array_map( array( self::class, 'fold_word' ), $words );
		$months = array_merge( self::MONTHS, array_filter( array_map( array( self::class, 'fold_word' ), $extra ) ) );
		$count  = count( $words );
		for ( $i = 1; $i < $count; $i++ ) {
			if ( ! in_array( $folded[ $i ], $months, true ) ) {
				continue;
			}
			$end = $i;
			if ( $end + 1 < $count && preg_match( '/^(\d{4}|\d{2})$/', $folded[ $end + 1 ] ) ) {
				++$end;
			}
			$closes = $end + 1 === $count
				|| '' === $folded[ $end + 1 ]
				|| (bool) preg_match( '/[:\-–—|,.;]$/u', $words[ $end ] );
			if ( ! $closes ) {
				continue;
			}
			$base = $i;
			while ( $base > 0 && ( in_array( $folded[ $base - 1 ], self::FILLERS, true ) || '' === $folded[ $base - 1 ] ) ) {
				--$base;
			}
			if ( 0 === $base ) {
				return null;
			}
			$base_words = array_slice( $words, 0, $base );
			return array(
				'key'    => self::key( $base_words ),
				'title'  => self::trim_title( implode( ' ', $base_words ) ),
				'suffix' => implode( ' ', array_slice( $words, $base ) ),
			);
		}
		return null;
	}

	public static function instalment( string $title ): ?array {
		$words  = self::words( $title );
		$folded = array_map( array( self::class, 'fold_word' ), $words );
		$count  = count( $words );
		if ( $count < 3 ) {
			return null;
		}
		$last = $folded[ $count - 1 ];
		$prev = $folded[ $count - 2 ];
		$num  = null;
		if ( in_array( $last, self::PART_WORDS, true ) && preg_match( '/^(\d{1,2})(η|ησ|οσ|ο|st|nd|rd|th)?$/u', $prev, $m ) ) {
			$num = (int) $m[1];
		} elseif ( in_array( $prev, self::PART_WORDS, true ) && preg_match( '/^(\d{1,2})$/', $last, $m ) ) {
			$num = (int) $m[1];
		}
		if ( null === $num || $num <= 0 ) {
			return null;
		}
		$base_words = array_slice( $words, 0, $count - 2 );
		$key        = self::key( $base_words );
		if ( '' === $key ) {
			return null;
		}
		return array(
			'key'    => $key,
			'title'  => self::trim_title( implode( ' ', $base_words ) ),
			'number' => $num,
			'suffix' => implode( ' ', array_slice( $words, $count - 2 ) ),
		);
	}

	public static function pay_once( string $title ): ?array {
		$words  = self::words( $title );
		$folded = array_map( array( self::class, 'fold_word' ), $words );
		while ( array() !== $folded && '' === end( $folded ) ) {
			array_pop( $folded );
			array_pop( $words );
		}
		$count = count( $folded );
		foreach ( self::PAY_ONCE as $ending ) {
			$n = count( $ending );
			if ( $count <= $n || array_slice( $folded, $count - $n ) !== $ending ) {
				continue;
			}
			$base_words = array_slice( $words, 0, $count - $n );
			$key        = self::key( $base_words );
			if ( '' === $key ) {
				return null;
			}
			return array(
				'key'    => $key,
				'title'  => self::trim_title( implode( ' ', $base_words ) ),
				'suffix' => implode( ' ', array_slice( $words, $count - $n ) ),
			);
		}
		return null;
	}

	private static function trim_title( string $title ): string {
		return trim( (string) preg_replace( '/[\s:\-–—|,.;]+$/u', '', $title ) );
	}
}
