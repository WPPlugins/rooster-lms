<?php

namespace RoosterLMS\I18n;

use RoosterLMS\Data\SqlPart;
defined( 'ABSPATH' ) || exit;

interface Provider {

	public function id(): string;

	public function default_language(): string;

	public function current_language(): string;

	public function current_choice(): string;

	public function languages(): array;

	public function post_language( int $post_id ): string;

	public function post_translations( int $post_id ): array;

	public function term_language( int $term_id ): string;

	public function term_translations( int $term_id ): array;

	public function switch_language( string $language ): void;

	public function locale( string $lang ): string;

	public function set_post_language( int $post_id, string $lang, int $translation_of = 0 ): void;

	public function plugin_code( string $bcp47 ): string;

	public function supports_strings(): bool;

	public function register_string( string $group, string $name, string $value ): void;

	public function translate_string( string $group, string $name, string $value, string $lang ): string;

	public function translate_strings( string $group, array $strings, string $lang ): array;

	public function delete_string( string $group, string $name ): void;

	public function import_string_translation( string $group, string $name, string $value, string $lang, string $translation, bool $overwrite = false ): bool;

	public function delete_string_translation( string $group, string $name, string $value, string $lang ): void;

	public function string_translation_url( string $group, string $name, string $value ): string;

	public function string_sql( string $group, string $name_sql, string $lang, string $alias ): array;
}
