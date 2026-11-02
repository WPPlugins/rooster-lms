<?php

namespace RoosterLMS\I18n;

use RoosterLMS\Data\SqlPart;
defined( 'ABSPATH' ) || exit;

final class PolylangProvider implements Provider, ContentLanguage {

	public function id(): string {
		return 'polylang';
	}

	public function default_language(): string {
		$code = function_exists( 'pll_default_language' ) ? Language::normalize( (string) pll_default_language( 'slug' ) ) : '';
		return '' !== $code ? $code : Language::site_language();
	}

	public function current_language(): string {
		$code = $this->current_choice();
		return '' !== $code ? $code : $this->default_language();
	}

	public function current_choice(): string {
		return function_exists( 'pll_current_language' ) ? Language::normalize( (string) pll_current_language( 'slug' ) ) : '';
	}

	public function languages(): array {
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return array( $this->default_language() );
		}
		$codes = array_map( array( Language::class, 'normalize' ), array_map( 'strval', (array) pll_languages_list( array( 'fields' => 'slug' ) ) ) );
		return array_values( array_unique( array_filter( $codes ) ) );
	}

	public function post_language( int $post_id ): string {
		return function_exists( 'pll_get_post_language' ) ? Language::normalize( (string) pll_get_post_language( $post_id, 'slug' ) ) : '';
	}

	public function post_translations( int $post_id ): array {
		if ( ! function_exists( 'pll_get_post_translations' ) ) {
			return array();
		}
		return $this->normalize_map( (array) pll_get_post_translations( $post_id ) );
	}

	public function term_language( int $term_id ): string {
		return function_exists( 'pll_get_term_language' ) ? Language::normalize( (string) pll_get_term_language( $term_id, 'slug' ) ) : '';
	}

	public function term_translations( int $term_id ): array {
		if ( ! function_exists( 'pll_get_term_translations' ) ) {
			return array();
		}
		return $this->normalize_map( (array) pll_get_term_translations( $term_id ) );
	}

	public function language_from_content(): bool {
		if ( ! function_exists( 'PLL' ) ) {
			return false;
		}
		$pll = PLL();
		return is_object( $pll ) && isset( $pll->options['force_lang'] ) && 0 === (int) $pll->options['force_lang'];
	}

	public function switch_language( string $language ): void {
		if ( ! function_exists( 'PLL' ) ) {
			return;
		}
		$pll = PLL();
		if ( ! is_object( $pll ) || ! isset( $pll->model ) || ! is_object( $pll->model ) || ! method_exists( $pll->model, 'get_language' ) ) {
			return;
		}
		$found = $pll->model->get_language( strtolower( Language::normalize( $language ) ) );
		if ( $found ) {
			$pll->curlang = $found;
		}
	}

	public function locale( string $lang ): string {
		if ( function_exists( 'pll_languages_list' ) ) {
			$slugs   = array_values( (array) pll_languages_list( array( 'fields' => 'slug' ) ) );
			$locales = array_values( (array) pll_languages_list( array( 'fields' => 'locale' ) ) );
			$wanted  = Language::normalize( $lang );
			foreach ( $slugs as $i => $slug ) {
				if ( Language::normalize( (string) $slug ) === $wanted && ! empty( $locales[ $i ] ) ) {
					return (string) $locales[ $i ];
				}
			}
		}
		return (string) get_locale();
	}

	public function set_post_language( int $post_id, string $lang, int $translation_of = 0 ): void {
		$code = $this->plugin_code( $lang );
		if ( '' === $code || ! function_exists( 'pll_set_post_language' ) ) {
			return;
		}
		pll_set_post_language( $post_id, $code );
		if ( $translation_of > 0 && $translation_of !== $post_id && function_exists( 'pll_get_post_translations' ) && function_exists( 'pll_save_post_translations' ) ) {
			$group          = (array) pll_get_post_translations( $translation_of );
			$group[ $code ] = $post_id;
			pll_save_post_translations( array_map( 'intval', $group ) );
		}
	}

	public function plugin_code( string $bcp47 ): string {
		$wanted = Language::normalize( $bcp47 );
		if ( '' === $wanted ) {
			return '';
		}
		if ( function_exists( 'pll_languages_list' ) ) {
			$slugs   = array_values( array_map( 'strval', (array) pll_languages_list( array( 'fields' => 'slug' ) ) ) );
			$locales = array_values( array_map( 'strval', (array) pll_languages_list( array( 'fields' => 'locale' ) ) ) );
			foreach ( $slugs as $i => $slug ) {
				if ( Language::normalize( $slug ) === $wanted || Language::normalize( $locales[ $i ] ?? '' ) === $wanted ) {
					return $slug;
				}
			}
		}
		return Language::primary( $wanted );
	}

	private function normalize_map( array $map ): array {
		$out = array();
		foreach ( $map as $slug => $id ) {
			$lang = Language::normalize( (string) $slug );
			if ( '' !== $lang && (int) $id > 0 ) {
				$out[ $lang ] = (int) $id;
			}
		}
		return $out;
	}

	public function supports_strings(): bool {
		return function_exists( 'pll_register_string' ) && function_exists( 'pll_translate_string' );
	}

	public function register_string( string $group, string $name, string $value ): void {
		if ( $this->supports_strings() && '' !== trim( $value ) ) {
			pll_register_string( $name, $value, $group );
		}
	}

	public function translate_string( string $group, string $name, string $value, string $lang ): string {
		$slug = $this->plugin_code( $lang );
		if ( ! $this->supports_strings() || '' === $value || '' === $slug ) {
			return '';
		}
		$out = pll_translate_string( $value, $slug );
		return is_string( $out ) && '' !== trim( $out ) && $out !== $value ? $out : '';
	}

	public function translate_strings( string $group, array $strings, string $lang ): array {
		$out = array();
		foreach ( $strings as $name => $value ) {
			$text = $this->translate_string( $group, (string) $name, (string) $value, $lang );
			if ( '' !== $text ) {
				$out[ (string) $name ] = $text;
			}
		}
		return $out;
	}

	public function delete_string( string $group, string $name ): void {
	}

	public function import_string_translation( string $group, string $name, string $value, string $lang, string $translation, bool $overwrite = false ): bool {
		$slug = $this->plugin_code( $lang );
		if ( ! $this->supports_strings() || ! class_exists( '\PLL_MO' ) || ! function_exists( 'PLL' ) || '' === $slug || '' === trim( $value ) || '' === trim( $translation ) ) {
			return false;
		}
		$language = PLL()->model->get_language( $slug );
		if ( ! $language ) {
			return false;
		}
		$mo = new \PLL_MO();
		$mo->import_from_db( $language );
		$have = $mo->translate( $value );
		if ( is_string( $have ) && '' !== $have && $have !== $value && ! $overwrite ) {
			return false;
		}
		$mo->add_entry( $mo->make_entry( $value, $translation ) );
		$mo->export_to_db( $language );
		return true;
	}

	public function delete_string_translation( string $group, string $name, string $value, string $lang ): void {
		$slug = $this->plugin_code( $lang );
		if ( ! $this->supports_strings() || ! class_exists( '\PLL_MO' ) || ! function_exists( 'PLL' ) || '' === $slug || '' === trim( $value ) ) {
			return;
		}
		$language = PLL()->model->get_language( $slug );
		if ( ! $language ) {
			return;
		}
		$mo = new \PLL_MO();
		$mo->import_from_db( $language );
		$key = $mo->make_entry( $value, '' )->key();
		if ( false !== $key && isset( $mo->entries[ $key ] ) ) {
			unset( $mo->entries[ $key ] );
			$mo->export_to_db( $language );
		}
	}

	public function string_translation_url( string $group, string $name, string $value ): string {
		if ( ! $this->supports_strings() ) {
			return '';
		}
		return add_query_arg(
			array(
				'page'  => 'mlang_strings',
				'group' => rawurlencode( $group ),
				's'     => rawurlencode( $value ),
			),
			admin_url( 'admin.php' )
		);
	}

	public function string_sql( string $group, string $name_sql, string $lang, string $alias ): array {
		return array(
			'join'  => SqlPart::of( '' ),
			'value' => 'NULL',
		);
	}
}
