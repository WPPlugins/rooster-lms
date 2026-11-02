<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

namespace RoosterLMS\I18n;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class WpmlProvider implements Provider {

	private ?array $languages = null;

	public function id(): string {
		return 'wpml';
	}

	public function default_language(): string {
		$code = Language::normalize( (string) apply_filters( 'wpml_default_language', null ) );
		return '' !== $code ? $code : Language::site_language();
	}

	public function current_language(): string {
		$code = $this->current_choice();
		return '' !== $code ? $code : $this->default_language();
	}

	public function current_choice(): string {
		$code = (string) apply_filters( 'wpml_current_language', null );
		return 'all' === $code ? '' : Language::normalize( $code );
	}

	public function languages(): array {
		if ( null !== $this->languages ) {
			return $this->languages;
		}
		$codes  = array();
		$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( is_array( $active ) ) {
			foreach ( array_keys( $active ) as $code ) {
				$codes[] = Language::normalize( (string) $code );
			}
		}
		if ( array() === array_filter( $codes ) ) {
			$codes = $this->languages_from_table();
		}
		$this->languages = array_values( array_unique( array_filter( $codes ) ) );
		return $this->languages;
	}

	public function post_language( int $post_id ): string {
		$type = get_post_type( $post_id );
		if ( ! $type ) {
			return '';
		}
		$code = apply_filters(
			'wpml_element_language_code',
			null,
			array(
				'element_id'   => $post_id,
				'element_type' => $type,
			)
		);
		return Language::normalize( (string) $code );
	}

	public function post_translations( int $post_id ): array {
		$type = get_post_type( $post_id );
		if ( ! $type ) {
			return array();
		}
		return $this->translations( $post_id, 'post_' . $type, false );
	}

	public function term_language( int $term_id ): string {
		$term = $this->term_element( $term_id );
		if ( null === $term ) {
			return '';
		}
		$code = apply_filters(
			'wpml_element_language_code',
			null,
			array(
				'element_id'   => $term['tt_id'],
				'element_type' => $term['taxonomy'],
			)
		);
		return Language::normalize( (string) $code );
	}

	public function term_translations( int $term_id ): array {
		$term = $this->term_element( $term_id );
		if ( null === $term ) {
			return array();
		}
		return $this->translations( $term['tt_id'], 'tax_' . $term['taxonomy'], true );
	}

	private function term_element( int $term_id ): ?array {
		if ( $term_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT term_taxonomy_id, taxonomy FROM %i WHERE term_id = %d ORDER BY term_taxonomy_id', $wpdb->term_taxonomy, $term_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- raw read on purpose (see above); one indexed row.
		if ( ! is_array( $rows ) || array() === $rows ) {
			return null;
		}
		$pick = $rows[0];
		foreach ( $rows as $row ) {
			if ( str_starts_with( (string) $row['taxonomy'], 'rooster_' ) ) {
				$pick = $row;
				break;
			}
		}
		return array(
			'tt_id'    => (int) $pick['term_taxonomy_id'],
			'taxonomy' => (string) $pick['taxonomy'],
		);
	}

	public function switch_language( string $language ): void {
		do_action( 'wpml_switch_language', strtolower( Language::normalize( $language ) ) );
	}

	public function locale( string $lang ): string {
		$code   = strtolower( Language::normalize( $lang ) );
		$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( '' !== $code && is_array( $active ) && isset( $active[ $code ]['default_locale'] ) && '' !== (string) $active[ $code ]['default_locale'] ) {
			return (string) $active[ $code ]['default_locale'];
		}
		if ( '' !== $code ) {
			global $wpdb;
			$table = $wpdb->prefix . 'icl_locale_map';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$locale = $wpdb->get_var( $wpdb->prepare( 'SELECT locale FROM %i WHERE code = %s LIMIT 1', $table, $code ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( is_string( $locale ) && '' !== $locale ) {
					return $locale;
				}
			}
		}
		return (string) get_locale();
	}

	public function set_post_language( int $post_id, string $lang, int $translation_of = 0 ): void {
		$type = get_post_type( $post_id );
		$code = $this->plugin_code( $lang );
		if ( ! $type || '' === $code ) {
			return;
		}
		$trid   = false;
		$source = null;
		if ( $translation_of > 0 && $translation_of !== $post_id ) {
			$other = get_post_type( $translation_of );
			if ( $other ) {
				$found  = apply_filters( 'wpml_element_trid', null, $translation_of, 'post_' . $other );
				$trid   = $found ? (int) $found : false;
				$source = $this->plugin_code( $this->post_language( $translation_of ) );
				$source = '' !== $source && $source !== $code ? $source : null;
			}
		}
		do_action(
			'wpml_set_element_language_details',
			array(
				'element_id'           => $post_id,
				'element_type'         => 'post_' . $type,
				'trid'                 => $trid,
				'language_code'        => $code,
				'source_language_code' => $source,
			)
		);
	}

	public function plugin_code( string $bcp47 ): string {
		return strtolower( Language::normalize( $bcp47 ) );
	}

	private function translations( int $element_id, string $element_type, bool $is_term ): array {
		$trid = apply_filters( 'wpml_element_trid', null, $element_id, $element_type );
		if ( ! $trid ) {
			return array();
		}
		$rows = apply_filters( 'wpml_get_element_translations', null, $trid, $element_type );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $code => $row ) {
			$lang = Language::normalize( (string) $code );
			if ( '' === $lang || ! is_object( $row ) ) {
				continue;
			}
			if ( $is_term ) {
				$term_id = isset( $row->term_id ) ? (int) $row->term_id : 0;
				if ( $term_id > 0 ) {
					$out[ $lang ] = $term_id;
				}
			} elseif ( isset( $row->element_id ) && (int) $row->element_id > 0 ) {
				$out[ $lang ] = (int) $row->element_id;
			}
		}
		return $out;
	}

	private function languages_from_table(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'icl_languages';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return array();
		}
		$codes = $wpdb->get_col( $wpdb->prepare( 'SELECT code FROM %i WHERE active = 1', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( array( Language::class, 'normalize' ), array_map( 'strval', (array) $codes ) );
	}

	public function supports_strings(): bool {
		return defined( 'WPML_ST_VERSION' ) && function_exists( 'icl_register_string' ) && function_exists( 'icl_translate' );
	}

	public function register_string( string $group, string $name, string $value ): void {
		if ( ! $this->supports_strings() || '' === trim( $value ) ) {
			return;
		}
		global $wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, value FROM %i WHERE domain_name_context_md5 = %s', $wpdb->prefix . 'icl_strings', md5( $group . $name ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$keep = array();
		if ( is_array( $row ) && (string) $row['value'] !== $value ) {
			$keep = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE string_id = %d AND value IS NOT NULL AND value <> %s', $wpdb->prefix . 'icl_string_translations', (int) $row['id'], '' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		icl_register_string( $group, $name, $value, false, $this->plugin_code( $this->default_language() ) );
		if ( array() !== $keep ) {
			Db::query( SqlPart::of( 'UPDATE %i SET status = %d WHERE id IN (', $wpdb->prefix . 'icl_string_translations', $this->complete() )->add( SqlPart::in_list( $keep ) )->add( ')' ) );
			if ( function_exists( 'icl_update_string_status' ) ) {
				icl_update_string_status( (int) $row['id'] );
			}
		}
	}

	private function complete(): int {
		return defined( 'ICL_TM_COMPLETE' ) ? (int) ICL_TM_COMPLETE : 10;
	}

	public function translate_string( string $group, string $name, string $value, string $lang ): string {
		if ( ! $this->supports_strings() || '' === $value ) {
			return '';
		}
		$has = false;
		$out = icl_translate( $group, $name, $value, false, $has, $this->plugin_code( $lang ) );
		return $has && is_string( $out ) && '' !== trim( $out ) ? $out : '';
	}

	public function translate_strings( string $group, array $strings, string $lang ): array {
		$code = $this->plugin_code( $lang );
		if ( ! $this->supports_strings() || '' === $code || array() === $strings ) {
			return array();
		}
		global $wpdb;
		$keys = array();
		foreach ( array_keys( $strings ) as $name ) {
			$keys[] = md5( $group . $name );
		}
		$out = array();
		foreach ( array_chunk( $keys, 500 ) as $chunk ) {
			$rows = Db::rows( SqlPart::of( 'SELECT s.name, IF(st.value IS NOT NULL AND st.value <> %s, st.value, st.mo_string) AS translation FROM %i s JOIN %i st ON st.string_id = s.id AND st.language = %s WHERE s.domain_name_context_md5 IN (', '', $wpdb->prefix . 'icl_strings', $wpdb->prefix . 'icl_string_translations', $code )->add( SqlPart::in_list( $chunk, '%s' ) )->add( ')' ) );
			foreach ( (array) $rows as $row ) {
				$text = trim( (string) ( $row['translation'] ?? '' ) );
				if ( '' !== $text ) {
					$out[ (string) $row['name'] ] = $text;
				}
			}
		}
		return $out;
	}

	public function translate_strings_many( array $strings, string $lang ): array {
		$code = $this->plugin_code( $lang );
		if ( ! $this->supports_strings() || '' === $code || array() === $strings ) {
			return array();
		}
		global $wpdb;
		$keys = array();
		foreach ( $strings as $group => $names ) {
			foreach ( array_keys( (array) $names ) as $name ) {
				$keys[ md5( $group . $name ) ] = array( (string) $group, (string) $name );
			}
		}
		$out = array();
		foreach ( array_chunk( array_keys( $keys ), 500 ) as $chunk ) {
			$rows = Db::rows( SqlPart::of( 'SELECT s.domain_name_context_md5 AS k, IF(st.value IS NOT NULL AND st.value <> %s, st.value, st.mo_string) AS translation FROM %i s JOIN %i st ON st.string_id = s.id AND st.language = %s WHERE s.domain_name_context_md5 IN (', '', $wpdb->prefix . 'icl_strings', $wpdb->prefix . 'icl_string_translations', $code )->add( SqlPart::in_list( $chunk, '%s' ) )->add( ')' ) );
			foreach ( (array) $rows as $row ) {
				$text = trim( (string) ( $row['translation'] ?? '' ) );
				$hit  = $keys[ (string) ( $row['k'] ?? '' ) ] ?? null;
				if ( '' !== $text && null !== $hit ) {
					$out[ $hit[0] ][ $hit[1] ] = $text;
				}
			}
		}
		return $out;
	}

	public function delete_string( string $group, string $name ): void {
		if ( $this->supports_strings() && function_exists( 'icl_unregister_string' ) ) {
			icl_unregister_string( $group, $name );
		}
	}

	public function import_string_translation( string $group, string $name, string $value, string $lang, string $translation, bool $overwrite = false ): bool {
		if ( ! $this->supports_strings() || ! function_exists( 'icl_add_string_translation' ) || '' === trim( $value ) || '' === trim( $translation ) ) {
			return false;
		}
		$code = $this->plugin_code( $lang );
		$id   = (int) icl_register_string( $group, $name, $value, false, $this->plugin_code( $this->default_language() ) );
		if ( $id <= 0 && function_exists( 'icl_get_string_id' ) ) {
			$id = (int) icl_get_string_id( $value, $group, $name );
		}
		if ( $id <= 0 || '' === $code ) {
			return false;
		}
		global $wpdb;
		$have = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE string_id = %d AND language = %s AND value IS NOT NULL AND value <> %s', $wpdb->prefix . 'icl_string_translations', $id, $code, '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null !== $have && ! $overwrite ) {
			return false;
		}
		icl_add_string_translation( $id, $code, $translation, defined( 'ICL_TM_COMPLETE' ) ? (int) ICL_TM_COMPLETE : 10 );
		return true;
	}

	public function delete_string_translation( string $group, string $name, string $value, string $lang ): void {
		$code = $this->plugin_code( $lang );
		if ( ! $this->supports_strings() || '' === $code ) {
			return;
		}
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE domain_name_context_md5 = %s', $wpdb->prefix . 'icl_strings', md5( $group . $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $id <= 0 ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE string_id = %d AND language = %s', $wpdb->prefix . 'icl_string_translations', $id, $code ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( function_exists( 'icl_update_string_status' ) ) {
			icl_update_string_status( $id );
		}
	}

	public function string_translation_url( string $group, string $name, string $value ): string {
		if ( ! $this->supports_strings() ) {
			return '';
		}
		$page = ( defined( 'WPML_ST_FOLDER' ) ? (string) WPML_ST_FOLDER : 'wpml-string-translation' ) . '/menu/string-translation.php';
		return add_query_arg(
			array(
				'page'    => rawurlencode( $page ),
				'context' => rawurlencode( $group ),
				'search'  => rawurlencode( $value ),
				'em'      => 1,
			),
			admin_url( 'admin.php' )
		);
	}

	public function string_sql( string $group, string $name_sql, string $lang, string $alias ): array {
		$code = $this->plugin_code( $lang );
		if ( ! $this->supports_strings() || '' === $code ) {
			return array(
				'join'  => SqlPart::of( '' ),
				'value' => 'NULL',
			);
		}
		global $wpdb;
		$s = $alias . '_s';
		$t = $alias . '_t';
		return array(
			'join'  => SqlPart::of( ' LEFT JOIN %i %i ON %i.domain_name_context_md5 = MD5(CONCAT(%s, ', $wpdb->prefix . 'icl_strings', $s, $s, $group )->add( $name_sql )->add( SqlPart::of( ')) LEFT JOIN %i %i ON %i.string_id = %i.id AND %i.language = %s', $wpdb->prefix . 'icl_string_translations', $t, $t, $s, $t, $code ) ),
			'value' => 'NULLIF(' . $t . ".value, '')",
		);
	}
}
