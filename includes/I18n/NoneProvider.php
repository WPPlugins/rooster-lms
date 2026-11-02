<?php

namespace RoosterLMS\I18n;

use RoosterLMS\Data\SqlPart;
defined( 'ABSPATH' ) || exit;

final class NoneProvider implements Provider {

	public function id(): string {
		return 'none';
	}

	public function default_language(): string {
		return Language::site_language();
	}

	public function current_language(): string {
		return Language::site_language();
	}

	public function current_choice(): string {
		return '';
	}

	public function languages(): array {
		return array( Language::site_language() );
	}

	public function post_language( int $post_id ): string {
		return $post_id > 0 ? Language::site_language() : '';
	}

	public function post_translations( int $post_id ): array {
		return $post_id > 0 ? array( Language::site_language() => $post_id ) : array();
	}

	public function term_language( int $term_id ): string {
		return $term_id > 0 ? Language::site_language() : '';
	}

	public function term_translations( int $term_id ): array {
		return $term_id > 0 ? array( Language::site_language() => $term_id ) : array();
	}

	public function switch_language( string $language ): void {
	}

	public function locale( string $lang ): string {
		return (string) get_locale();
	}

	public function set_post_language( int $post_id, string $lang, int $translation_of = 0 ): void {
	}

	public function plugin_code( string $bcp47 ): string {
		return Language::normalize( $bcp47 );
	}

	public function supports_strings(): bool {
		return false;
	}

	public function register_string( string $group, string $name, string $value ): void {
	}

	public function translate_string( string $group, string $name, string $value, string $lang ): string {
		return '';
	}

	public function translate_strings( string $group, array $strings, string $lang ): array {
		return array();
	}

	public function delete_string( string $group, string $name ): void {
	}

	public function import_string_translation( string $group, string $name, string $value, string $lang, string $translation, bool $overwrite = false ): bool {
		return false;
	}

	public function delete_string_translation( string $group, string $name, string $value, string $lang ): void {
	}

	public function string_translation_url( string $group, string $name, string $value ): string {
		return '';
	}

	public function string_sql( string $group, string $name_sql, string $lang, string $alias ): array {
		return array(
			'join'  => SqlPart::of( '' ),
			'value' => 'NULL',
		);
	}
}
