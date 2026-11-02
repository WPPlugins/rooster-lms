<?php

namespace RoosterLMS\Orgs;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class OrgKind {

	public const FIELD = 'kind';

	public const MAX = 64;

	public static function clean( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return trim( mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $value ) ) ), 0, self::MAX ) );
	}

	public static function label( Org $org, string $lang ): string {
		$kind = $org->settings->kind;
		if ( '' === $kind ) {
			return '';
		}
		return self::labels( array( $org->id => $kind ), $lang )[ $org->id ] ?? $kind;
	}

	public static function labels( array $kinds, string $lang ): array {
		$kinds = array_filter( $kinds, static fn( $kind ): bool => is_string( $kind ) && '' !== $kind );
		if ( array() === $kinds ) {
			return array();
		}
		return Services::strings()->translate_many( TextObject::ORG, $kinds, $lang, self::FIELD );
	}

	public static function of_template( string $key, ?array $body = null ): array {
		$none = array(
			'text' => '',
			'i18n' => array(),
		);
		if ( in_array( $key, Templates::BUILTINS, true ) ) {
			return $none;
		}
		$entry = Templates::v2()[ $key ] ?? null;
		if ( null !== $entry || null !== $body ) {
			if ( 'builtin' === ( $entry['kind'] ?? $body['kind'] ?? '' ) ) {
				return $none;
			}
			return self::of_label( $body['label'] ?? $entry['label'] ?? null );
		}
		$v1 = Levels::v1_templates()[ $key ] ?? null;
		return null === $v1 ? $none : array(
			'text' => self::clean( $v1['label'] ?? '' ),
			'i18n' => array(),
		);
	}

	private static function of_label( $label ): array {
		$text = self::clean( Templates::text( $label, Names::default_language() ) );
		$i18n = array();
		if ( '' !== $text && is_array( $label ) ) {
			$others = Names::other_languages();
			foreach ( $label as $code => $value ) {
				$lang  = Names::match( (string) $code );
				$value = self::clean( $value );
				if ( '' !== $lang && in_array( $lang, $others, true ) && '' !== $value && $value !== $text && ! isset( $i18n[ $lang ] ) ) {
					$i18n[ $lang ] = $value;
				}
			}
		}
		return array(
			'text' => $text,
			'i18n' => $i18n,
		);
	}

	public static function resolve( string $typed, string $template ): array {
		$typed = self::clean( $typed );
		$texts = '' === $typed ? array( 'text' => '' ) : self::of_template( $template );
		if ( '' !== $texts['text'] && ( $typed === $texts['text'] || in_array( $typed, $texts['i18n'], true ) ) ) {
			return $texts;
		}
		return array(
			'text' => $typed,
			'i18n' => array(),
		);
	}

	public static function suggestions(): array {
		$out = array();
		foreach ( Templates::all() as $key => $template ) {
			if ( empty( $template['offered'] ) || 'builtin' === $template['kind'] || in_array( (string) $key, Templates::BUILTINS, true ) ) {
				continue;
			}
			$label = self::clean( $template['label'] );
			if ( '' !== $label && ! in_array( $label, $out, true ) ) {
				$out[] = $label;
			}
		}
		return $out;
	}

	public static function import( int $org_id, string $text, array $i18n ): void {
		if ( '' === $text || array() === $i18n ) {
			return;
		}
		Services::org_repo()->forget( $org_id );
		$org = Services::org_repo()->get( $org_id );
		if ( null === $org || $org->settings->kind !== $text ) {
			return;
		}
		foreach ( $i18n as $lang => $value ) {
			Services::strings()->import_translation( TextObject::ORG, $org_id, $text, (string) $lang, (string) $value, false, self::FIELD );
		}
	}
}
