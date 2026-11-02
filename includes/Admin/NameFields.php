<?php

namespace RoosterLMS\Admin;

use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Strings;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class NameFields {

	public const LANG_FIELD = 'rooster_lms_edit_lang';

	public const LANG_ARG = 'rl_lang';

	public static function language(): string {
		$asked = Request::text( self::LANG_ARG, 35 );
		if ( '' !== $asked && '' !== Names::match( $asked ) ) {
			return Strings::edit_language( $asked );
		}
		return Strings::edit_language( Names::display_language() );
	}

	public static function multilingual(): bool {
		return count( Names::languages() ) > 1 && ! Strings::writes_stored( Names::other_languages()[0] ?? '' );
	}

	public static function flag( string $lang ): string {
		static $wpml = null;
		if ( null === $wpml ) {
			$wpml = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
			$wpml = is_array( $wpml ) ? $wpml : array();
		}
		$name = Names::native_name( $lang );
		foreach ( $wpml as $code => $info ) {
			if ( is_array( $info ) && \RoosterLMS\I18n\Language::normalize( (string) $code ) === $lang && is_string( $info['country_flag_url'] ?? null ) && '' !== $info['country_flag_url'] ) {
				return '<img class="rooster-lms-flag" src="' . esc_url( $info['country_flag_url'] ) . '" width="18" height="12" alt="' . esc_attr( $name ) . '" title="' . esc_attr( $name ) . '" />';
			}
		}
		return '<span class="rooster-lms-flag rooster-lms-flag--code" title="' . esc_attr( $name ) . '">' . esc_html( strtoupper( $lang ) ) . '</span>';
	}

	public static function column_languages(): array {
		if ( ! self::multilingual() ) {
			return array();
		}
		$shown = self::language();
		return array_values( array_filter( Names::languages(), static fn( string $lang ): bool => $lang !== $shown ) );
	}

	public static function column_header(): string {
		$out = '';
		foreach ( self::column_languages() as $lang ) {
			$out .= self::flag( $lang ) . ' ';
		}
		return trim( $out );
	}

	public static function column_state( TextObject $type, array $defaults ): array {
		$out = array();
		foreach ( self::column_languages() as $lang ) {
			$out[ $lang ] = Names::default_language() === $lang ? array_fill_keys( array_keys( $defaults ), true ) : Services::strings()->has_translations( $type, $defaults, $lang );
		}
		return $out;
	}

	public static function column_cell( array $state, int $id, string $edit_url ): string {
		$out = '';
		foreach ( $state as $lang => $has ) {
			$name = Names::native_name( (string) $lang );
			$edit = ! empty( $has[ $id ] );
			/* translators: %s: language name, e.g. "English". */
			$label = sprintf( $edit ? __( 'Edit the %s version', 'rooster-lms' ) : __( 'Add the %s version', 'rooster-lms' ), $name );
			$icon  = \RoosterLMS\UI\Ui::kit_markup() && class_exists( '\Rooster\Admin\Icons' ) ? \Rooster\Admin\Icons::svg( $edit ? 'pencil' : 'plus', 15 ) : '';
			$icon  = '' !== $icon ? $icon : '<span class="dashicons ' . ( $edit ? 'dashicons-edit' : 'dashicons-plus' ) . '" aria-hidden="true"></span>';
			$out  .= '<a class="rooster-lms-lang-link" href="' . esc_url( add_query_arg( self::LANG_ARG, $lang, $edit_url ) ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '" data-lang="' . esc_attr( (string) $lang ) . '">' . $icon . '</a> ';
		}
		return trim( $out );
	}

	public static function language_bar( string $url, string $mode = 'edit' ): string {
		if ( ! self::multilingual() ) {
			return '';
		}
		$shown   = self::language();
		$label   = esc_attr__( 'Languages', 'rooster-lms' );
		$editing = 'list' === $mode
			/* translators: %s: language name in that language, e.g. "English". */
			? sprintf( __( 'Showing names in: %s', 'rooster-lms' ), Names::native_name( $shown ) )
			/* translators: %s: language name in that language, e.g. "English". */
			: sprintf( __( 'Editing: %s', 'rooster-lms' ), Names::native_name( $shown ) );
		$html = '<div class="rooster-lms-lang-bar" role="navigation" aria-label="' . $label . '"><span class="screen-reader-text">' . esc_html( $editing ) . '</span>';
		foreach ( Names::languages() as $lang ) {
			$current = $lang === $shown;
			$html   .= '<a class="rooster-lms-lang-bar__item' . ( $current ? ' is-current' : '' ) . '" href="' . esc_url( add_query_arg( self::LANG_ARG, $lang, remove_query_arg( self::LANG_ARG, $url ) ) ) . '"' . ( $current ? ' aria-current="true"' : '' ) . ' data-lang="' . esc_attr( $lang ) . '"><span class="rooster-lms-lang-bar__flag" aria-hidden="true">' . self::flag( $lang ) . '</span><span class="rooster-lms-lang-bar__name">' . esc_html( Names::native_name( $lang ) ) . '</span></a>';
		}
		return $html . '</div>';
	}

	public static function shared_note(): string {
		return self::edits_stored() ? '' : '<span class="description rooster-lms-shared-note">' . esc_html__( 'Shared by all languages.', 'rooster-lms' ) . '</span>';
	}

	public static function keep_language( string $url, string $lang = '' ): string {
		$lang = '' !== $lang ? $lang : self::language();
		return Strings::writes_stored( $lang ) ? remove_query_arg( self::LANG_ARG, $url ) : add_query_arg( self::LANG_ARG, $lang, $url );
	}

	public static function edits_stored(): bool {
		return Strings::writes_stored( self::language() );
	}

	public static function hidden(): string {
		return '<input type="hidden" name="' . esc_attr( self::LANG_FIELD ) . '" value="' . esc_attr( self::language() ) . '" />';
	}

	public static function posted_language(): string {
		$lang = Request::posted_text( self::LANG_FIELD, 35 );
		return Strings::writes_stored( $lang ) ? '' : Strings::edit_language( $lang );
	}

	public static function save( TextObject $type, int $id, string $base, string $text, callable $store, string $field = '' ): void {
		$lang = self::posted_language();
		if ( '' === $lang ) {
			$store( $text );
			return;
		}
		Services::strings()->save_translation( $type, $id, $base, $lang, $text, AdminPost::actor(), $field );
	}

	public static function created( TextObject $type, int $id, string $text, string $field = '' ): void {
		$lang = self::posted_language();
		if ( '' !== $lang && $id > 0 ) {
			Services::strings()->created_in( $type, $id, $text, $lang, AdminPost::actor(), $field );
		}
	}

	public static function value( TextObject $type, int $id, string $base, string $field = '' ): string {
		return $id > 0 ? Services::strings()->edit_value( $type, $id, $base, self::language(), $field ) : $base;
	}
}
