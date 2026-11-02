<?php

namespace RoosterLMS\Rest;

use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class Translations {

	public static function of( TextObject $type, array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		$out = array_fill_keys( $ids, array() );
		if ( array() === $ids ) {
			return $out;
		}
		$defaults = self::defaults( $type, $ids );
		foreach ( self::other_languages() as $lang ) {
			foreach ( Services::strings()->translate_many( $type, $defaults, $lang ) as $id => $text ) {
				if ( $text !== $defaults[ $id ] ) {
					$out[ (int) $id ][ $lang ] = (string) $text;
				}
			}
		}
		return $out;
	}

	public static function save( TextObject $type, int $id, array $names, Actor $actor ): void {
		unset( $actor );
		$default = self::default_language();
		$stored  = self::defaults( $type, array( $id ) )[ $id ] ?? '';
		foreach ( $names as $lang => $name ) {
			$lang = Language::normalize( (string) $lang );
			if ( '' !== $lang && $lang !== $default && '' !== $stored ) {
				Services::strings()->import_translation( $type, $id, $stored, $lang, (string) $name, true );
			}
		}
	}

	private static function defaults( TextObject $type, array $ids ): array {
		return match ( $type ) {
			TextObject::ORG => Services::org_repo()->names( $ids ),
			TextObject::JOB_ROLE => Services::job_role_repo()->names( $ids ),
			TextObject::LOCATION => Services::location_repo()->names( $ids ),
			TextObject::AUDIENCE => Services::audience_repo()->names( $ids ),
			default => array(),
		};
	}

	public static function split( ?string $name, array $names ): array {
		$default = self::default_language();
		if ( isset( $names[ $default ] ) ) {
			if ( null === $name && '' !== trim( $names[ $default ] ) ) {
				$name = $names[ $default ];
			}
			unset( $names[ $default ] );
		}
		return array( $name, $names );
	}

	public static function label( string $name, array $names, string $lang ): string {
		$text = $names[ $lang ] ?? '';
		return '' !== $text ? $text : $name;
	}

	private static function other_languages(): array {
		$default = self::default_language();
		return array_values( array_filter( Args::languages(), static fn( string $lang ): bool => $lang !== $default ) );
	}

	private static function default_language(): string {
		return Language::normalize( Providers::current()->default_language() );
	}
}
