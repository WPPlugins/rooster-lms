<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Fold {

	private const GREEK = array(
		'ά' => 'α',
		'έ' => 'ε',
		'ή' => 'η',
		'ί' => 'ι',
		'ό' => 'ο',
		'ύ' => 'υ',
		'ώ' => 'ω',
		'ϊ' => 'ι',
		'ΐ' => 'ι',
		'ϋ' => 'υ',
		'ΰ' => 'υ',
		'Ά' => 'α',
		'Έ' => 'ε',
		'Ή' => 'η',
		'Ί' => 'ι',
		'Ό' => 'ο',
		'Ύ' => 'υ',
		'Ώ' => 'ω',
		'Ϊ' => 'ι',
		'Ϋ' => 'υ',
	);

	private const POLYTONIC = array(
		array( 0x1F00, 0x1F0F, 'α' ),
		array( 0x1F10, 0x1F1D, 'ε' ),
		array( 0x1F20, 0x1F2F, 'η' ),
		array( 0x1F30, 0x1F3F, 'ι' ),
		array( 0x1F40, 0x1F4D, 'ο' ),
		array( 0x1F50, 0x1F5F, 'υ' ),
		array( 0x1F60, 0x1F6F, 'ω' ),
		array( 0x1F70, 0x1F71, 'α' ),
		array( 0x1F72, 0x1F73, 'ε' ),
		array( 0x1F74, 0x1F75, 'η' ),
		array( 0x1F76, 0x1F77, 'ι' ),
		array( 0x1F78, 0x1F79, 'ο' ),
		array( 0x1F7A, 0x1F7B, 'υ' ),
		array( 0x1F7C, 0x1F7D, 'ω' ),
		array( 0x1F80, 0x1F8F, 'α' ),
		array( 0x1F90, 0x1F9F, 'η' ),
		array( 0x1FA0, 0x1FAF, 'ω' ),
		array( 0x1FB0, 0x1FBC, 'α' ),
		array( 0x1FBE, 0x1FBE, 'ι' ),
		array( 0x1FC2, 0x1FC4, 'η' ),
		array( 0x1FC6, 0x1FC7, 'η' ),
		array( 0x1FC8, 0x1FC9, 'ε' ),
		array( 0x1FCA, 0x1FCC, 'η' ),
		array( 0x1FD0, 0x1FDB, 'ι' ),
		array( 0x1FE0, 0x1FE3, 'υ' ),
		array( 0x1FE4, 0x1FE5, 'ρ' ),
		array( 0x1FE6, 0x1FEB, 'υ' ),
		array( 0x1FEC, 0x1FEC, 'ρ' ),
		array( 0x1FF2, 0x1FF7, 'ω' ),
		array( 0x1FF8, 0x1FF9, 'ο' ),
		array( 0x1FFA, 0x1FFC, 'ω' ),
	);

	private static ?array $map = null;

	public static function fold( string $text, ?bool $use_intl = null ): string {
		$text = mb_strtolower( $text, 'UTF-8' );
		$intl = false !== $use_intl && class_exists( \Normalizer::class );
		if ( $intl ) {
			$normal = \Normalizer::normalize( $text, \Normalizer::FORM_D );
			$text   = is_string( $normal ) ? $normal : $text;
		} else {
			$text = strtr( $text, self::map() );
		}
		$text = (string) preg_replace( '/\p{Mn}+/u', '', $text );
		$text = remove_accents( $text, 'en_US' );
		$text = str_replace( 'ς', 'σ', $text );
		$text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
		return trim( $text );
	}

	private static function map(): array {
		if ( null === self::$map ) {
			$map = self::GREEK;
			foreach ( self::POLYTONIC as $range ) {
				for ( $cp = $range[0]; $cp <= $range[1]; $cp++ ) {
					$char = mb_chr( $cp, 'UTF-8' );
					if ( is_string( $char ) && 1 === preg_match( '/^\p{L}$/u', $char ) ) {
						$map[ $char ] = $range[2];
					}
				}
			}
			self::$map = $map;
		}
		return self::$map;
	}

	public static function name_key( \WP_User $user ): string {
		$parts = array(
			(string) $user->first_name,
			(string) $user->last_name,
			(string) $user->display_name,
			(string) $user->user_login,
			(string) $user->user_email,
		);
		$words = array();
		foreach ( explode( ' ', self::fold( implode( ' ', $parts ) ) ) as $word ) {
			if ( '' !== $word && ! in_array( $word, $words, true ) ) {
				$words[] = $word;
			}
		}
		return mb_substr( ' ' . implode( ' ', $words ), 0, 190 );
	}

	public static function sort_titles( array $titles ): array {
		$keys = array();
		foreach ( $titles as $key => $title ) {
			$keys[ $key ] = self::fold( (string) $title );
		}
		uksort(
			$titles,
			static function ( $a, $b ) use ( $keys, $titles ): int {
				$order = strnatcmp( $keys[ $a ], $keys[ $b ] );
				return 0 !== $order ? $order : strnatcmp( (string) $titles[ $a ], (string) $titles[ $b ] );
			}
		);
		return $titles;
	}
}
