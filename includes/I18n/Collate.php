<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Collate {

	private static array $collators = array();

	private const OWN_SCRIPT_FIRST = array(
		'el' => '/^[\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}]/u',
	);

	public static function sort( array $items, callable $name_of, string $lang = '', ?bool $use_intl = null ): array {
		$list  = array_is_list( $items );
		$names = array();
		foreach ( $items as $key => $item ) {
			$names[ $key ] = (string) $name_of( $item, $key );
		}
		$lang = '' !== $lang ? $lang : Names::display_language();
		uksort(
			$items,
			static function ( $a, $b ) use ( $names, $lang, $use_intl ): int {
				return self::compare( $names[ $a ], $names[ $b ], $lang, $use_intl );
			}
		);
		return $list ? array_values( $items ) : $items;
	}

	public static function texts( array $texts, string $lang = '', ?bool $use_intl = null ): array {
		return self::sort( $texts, static fn( $text ): string => (string) $text, $lang, $use_intl );
	}

	public static function compare( string $a, string $b, string $lang = '', ?bool $use_intl = null ): int {
		if ( $a === $b ) {
			return 0;
		}
		$lang     = '' !== $lang ? $lang : Names::display_language();
		$collator = false !== $use_intl ? self::collator( $lang ) : null;
		if ( null !== $collator ) {
			$order = $collator->compare( $a, $b );
			if ( is_int( $order ) && 0 !== $order ) {
				return $order;
			}
		} else {
			$order = self::fallback( $a, $b, $lang );
			if ( 0 !== $order ) {
				return $order;
			}
		}
		return strcmp( $b, $a ) <=> 0;
	}

	private static function fallback( string $a, string $b, string $lang ): int {
		$fa      = Fold::fold( $a, false );
		$fb      = Fold::fold( $b, false );
		$pattern = self::OWN_SCRIPT_FIRST[ Language::primary( $lang ) ] ?? '';
		if ( '' !== $pattern ) {
			$ga = 1 === preg_match( $pattern, $fa ) ? 0 : 1;
			$gb = 1 === preg_match( $pattern, $fb ) ? 0 : 1;
			if ( $ga !== $gb ) {
				return $ga <=> $gb;
			}
		}
		$order = strnatcmp( $fa, $fb );
		return 0 !== $order ? $order : strnatcmp( mb_strtolower( $a, 'UTF-8' ), mb_strtolower( $b, 'UTF-8' ) );
	}

	private static function collator( string $lang ): ?\Collator {
		if ( ! class_exists( \Collator::class ) ) {
			return null;
		}
		$locale = str_replace( '-', '_', Language::normalize( $lang ) );
		$locale = '' !== $locale ? $locale : 'root';
		if ( ! array_key_exists( $locale, self::$collators ) ) {
			try {
				$collator = new \Collator( $locale );
				$collator->setAttribute( \Collator::NUMERIC_COLLATION, \Collator::ON );
			} catch ( \Throwable $e ) {
				unset( $e );
				$collator = null;
			}
			self::$collators[ $locale ] = $collator;
		}
		return self::$collators[ $locale ];
	}
}
