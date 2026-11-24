<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Words {

	public static function in_sentence( string $title ): string {
		$parts = preg_split( '/(\s+)/u', trim( $title ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( is_array( $parts ) ? $parts : array( $title ) as $part ) {
			if ( '' === trim( $part ) || ( mb_strlen( $part, 'UTF-8' ) > 1 && mb_strtoupper( $part, 'UTF-8' ) === $part ) ) {
				$out .= $part;
				continue;
			}
			$out .= mb_strtolower( mb_substr( $part, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $part, 1, null, 'UTF-8' );
		}
		return $out;
	}

	public static function number( int $n ): string {
		/* translators: The language a count is written in words in («Six of fourteen courses»): "en" or "el"; any other value writes digits. */
		$lang  = _x( 'en', 'numbers in words', 'rooster-lms' );
		$words = $n > 0 && $n < 100 ? match ( $lang ) {
			'en' => self::english( $n ),
			'el' => self::greek( $n ),
			default => '',
		} : '';
		return '' !== $words ? $words : Format::number( $n );
	}

	public static function capitalise( string $text ): string {
		return '' === $text ? '' : mb_strtoupper( mb_substr( $text, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $text, 1, null, 'UTF-8' );
	}

	private static function english( int $n ): string {
		$ones = array( '', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen' );
		$tens = array( '', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety' );
		if ( $n < 20 ) {
			return $ones[ $n ];
		}
		return $tens[ intdiv( $n, 10 ) ] . ( 0 === $n % 10 ? '' : '-' . $ones[ $n % 10 ] );
	}

	private static function greek( int $n ): string {
		$ones = array( '', 'ένα', 'δύο', 'τρία', 'τέσσερα', 'πέντε', 'έξι', 'επτά', 'οκτώ', 'εννέα', 'δέκα', 'έντεκα', 'δώδεκα', 'δεκατρία', 'δεκατέσσερα', 'δεκαπέντε', 'δεκαέξι', 'δεκαεπτά', 'δεκαοκτώ', 'δεκαεννέα' );
		$tens = array( '', '', 'είκοσι', 'τριάντα', 'σαράντα', 'πενήντα', 'εξήντα', 'εβδομήντα', 'ογδόντα', 'ενενήντα' );
		if ( $n < 20 ) {
			return $ones[ $n ];
		}
		return $tens[ intdiv( $n, 10 ) ] . ( 0 === $n % 10 ? '' : ' ' . $ones[ $n % 10 ] );
	}

	public static function whole_sentences( string $text, int $words ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' === $text ) {
			return '';
		}
		$parts = preg_split( '/(?<=[.!?…;])\s+(?=[\p{Lu}\p{N}«"“‘(])/u', $text );
		$parts = is_array( $parts ) ? $parts : array( $text );
		$out   = array_shift( $parts );
		$count = count( preg_split( '/\s+/u', $out ) );
		foreach ( $parts as $part ) {
			$count += count( preg_split( '/\s+/u', $part ) );
			if ( $count > $words ) {
				break;
			}
			$out .= ' ' . $part;
		}
		return $out;
	}
}
