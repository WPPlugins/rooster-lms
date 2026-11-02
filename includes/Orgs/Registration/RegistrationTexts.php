<?php

namespace RoosterLMS\Orgs\Registration;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;
use RoosterLMS\Orgs\Org;

defined( 'ABSPATH' ) || exit;

final class RegistrationTexts {

	public static function sync( Org $org, ?FieldSet $before, FieldSet $after, string $lang = '', array $translations = array() ): void {
		$strings = Services::strings();
		$was     = null === $before ? array() : $before->texts();
		$now     = $after->texts();
		foreach ( self::changed( $was, $now ) as $field => $text ) {
			$strings->register( TextObject::ORG, $org->id, $text, $field, (string) ( $was[ $field ] ?? '' ) );
		}
		$gone = self::gone( $was, $now );
		if ( array() !== $gone ) {
			$strings->unregister_fields( TextObject::ORG, $org->id, $gone );
		}
		$lang = Names::match( $lang );
		if ( '' === $lang || Names::default_language() === $lang ) {
			return;
		}
		foreach ( self::translated( $translations, $now ) as $field => $text ) {
			$strings->import_translation( TextObject::ORG, $org->id, $now[ $field ], $lang, $text, true, $field );
		}
	}

	public static function changed( array $was, array $now ): array {
		return array_filter( $now, static fn( string $text, string $field ): bool => ( $was[ $field ] ?? null ) !== $text, ARRAY_FILTER_USE_BOTH );
	}

	public static function gone( array $was, array $now ): array {
		return array_values( array_map( 'strval', array_keys( array_diff_key( $was, $now ) ) ) );
	}

	public static function translated( array $translations, array $now ): array {
		$out = array();
		foreach ( $translations as $id => $parts ) {
			foreach ( is_array( $parts ) ? $parts : array() as $part => $text ) {
				$part  = (string) $part;
				$field = 'regf_' . (int) $id . '_' . $part;
				if ( 1 !== preg_match( '/^(label|help|o[1-9][0-9]{0,4})$/', $part ) || ! isset( $now[ $field ] ) ) {
					continue;
				}
				$text = trim( (string) $text );
				if ( '' !== $text && $text !== $now[ $field ] ) {
					$out[ $field ] = $text;
				}
			}
		}
		return $out;
	}
}
