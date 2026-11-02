<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Names {

	public static function display_language(): string {
		if ( Switcher::switched() ) {
			return Switcher::current();
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			$lang = InterfaceLanguage::language();
			return '' !== $lang ? $lang : self::default_language();
		}
		$lang = Language::normalize( Switcher::current() );
		return '' !== $lang ? $lang : self::default_language();
	}

	public static function admin_language(): string {
		$user  = get_current_user_id();
		$wants = array();
		if ( $user > 0 && 'wpml' === Providers::current()->id() ) {
			$wants[] = (string) get_user_meta( $user, 'icl_admin_language', true );
		}
		$wants[] = (string) determine_locale();
		foreach ( $wants as $want ) {
			$match = self::match( $want );
			if ( '' !== $match ) {
				return $match;
			}
		}
		return '';
	}

	public static function default_language(): string {
		$lang = Language::normalize( Providers::current()->default_language() );
		return '' !== $lang ? $lang : Language::site_language();
	}

	public static function languages(): array {
		$out = array( self::default_language() );
		foreach ( Providers::current()->languages() as $lang ) {
			$lang = Language::normalize( (string) $lang );
			if ( '' !== $lang && ! in_array( $lang, $out, true ) ) {
				$out[] = $lang;
			}
		}
		return $out;
	}

	public static function other_languages(): array {
		return array_values( array_slice( self::languages(), 1 ) );
	}

	public static function native_name( string $lang ): string {
		static $wpml = null;
		if ( null === $wpml ) {
			$wpml = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
			$wpml = is_array( $wpml ) ? $wpml : array();
		}
		foreach ( $wpml as $code => $info ) {
			if ( Language::normalize( (string) $code ) === $lang && is_array( $info ) && isset( $info['native_name'] ) && is_string( $info['native_name'] ) && '' !== $info['native_name'] ) {
				return $info['native_name'];
			}
		}
		if ( function_exists( 'locale_get_display_language' ) ) {
			$name = locale_get_display_language( $lang, $lang );
			if ( is_string( $name ) && '' !== $name && $name !== $lang ) {
				return mb_convert_case( $name, MB_CASE_TITLE, 'UTF-8' );
			}
		}
		return $lang;
	}

	public static function match( string $code ): string {
		$code = Language::normalize( $code );
		if ( '' === $code ) {
			return '';
		}
		$languages = self::languages();
		if ( in_array( $code, $languages, true ) ) {
			return $code;
		}
		$primary = Language::primary( $code );
		foreach ( $languages as $lang ) {
			if ( Language::primary( $lang ) === $primary ) {
				return $lang;
			}
		}
		return '';
	}
}
