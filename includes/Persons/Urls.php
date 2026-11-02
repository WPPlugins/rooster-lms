<?php

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filters.

namespace RoosterLMS\Persons;

use RoosterLMS\Core\Settings;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class Urls {

	private static array $homes = array();

	private static array $bases = array();

	private static ?bool $pretty = null;

	public static function base( string $lang = '' ): string {
		$lang = '' === $lang ? Names::default_language() : self::lang( $lang );
		if ( isset( self::$bases[ $lang ] ) ) {
			return self::$bases[ $lang ];
		}
		$base = Settings::base( 'person_base' );
		$base = '' !== $base ? $base : 'persons';
		if ( 'wpml' === Providers::current()->id() && Names::default_language() !== $lang ) {
			$code       = Providers::current()->plugin_code( $lang );
			$translated = '' !== $code ? apply_filters( 'wpml_get_translated_slug', $base, PersonsModule::POST_TYPE, $code ) : $base;
			$base       = is_string( $translated ) && '' !== trim( $translated, '/' ) ? urldecode( trim( $translated, '/' ) ) : $base;
		}
		self::$bases[ $lang ] = $base;
		return $base;
	}

	public static function profile( string $slug, string $lang = '' ): string {
		$lang = self::lang( $lang );
		if ( null === self::$pretty ) {
			self::$pretty = '' !== (string) get_option( 'permalink_structure' );
		}
		if ( ! self::$pretty ) {
			return add_query_arg( PersonsModule::POST_TYPE, rawurlencode( $slug ), self::home( $lang ) );
		}
		$path = implode( '/', array_map( 'rawurlencode', explode( '/', self::base( $lang ) ) ) ) . '/' . rawurlencode( $slug );
		return self::home( $lang ) . user_trailingslashit( $path );
	}

	public static function committee( PersonGroup $group, string $lang = '' ): string {
		$page = self::committee_page( $group, $lang );
		if ( $page <= 0 ) {
			return '';
		}
		$url = get_permalink( $page );
		return is_string( $url ) ? $url . '#' . rawurlencode( $group->slug ) : '';
	}

	public static function committee_page( PersonGroup $group, string $lang = '' ): int {
		if ( null === $group->page_id || 'publish' !== get_post_status( $group->page_id ) ) {
			return 0;
		}
		$page     = $group->page_id;
		$lang     = self::lang( $lang );
		$provider = Providers::current();
		if ( 'none' !== $provider->id() && Language::normalize( $provider->post_language( $page ) ) !== $lang ) {
			foreach ( $provider->post_translations( $page ) as $other ) {
				$other = (int) $other;
				if ( $other > 0 && Language::normalize( $provider->post_language( $other ) ) === $lang && 'publish' === get_post_status( $other ) ) {
					$page = $other;
					break;
				}
			}
		}
		return (int) $page;
	}

	public static function forget(): void {
		self::$homes  = array();
		self::$bases  = array();
		self::$pretty = null;
	}

	private static function home( string $lang ): string {
		if ( isset( self::$homes[ $lang ] ) ) {
			return self::$homes[ $lang ];
		}
		$home     = trailingslashit( home_url( '/' ) );
		$provider = Providers::current();
		if ( Names::default_language() !== $lang ) {
			$code = $provider->plugin_code( $lang );
			if ( 'polylang' === $provider->id() && function_exists( 'pll_home_url' ) && '' !== $code ) {
				$home = trailingslashit( (string) pll_home_url( $code ) );
			} elseif ( 'wpml' === $provider->id() && '' !== $code ) {
				$found = apply_filters( 'wpml_permalink', $home, $code, true );
				$home  = is_string( $found ) && '' !== $found ? trailingslashit( $found ) : $home;
			}
		}
		self::$homes[ $lang ] = $home;
		return $home;
	}

	private static function lang( string $lang ): string {
		$match = Names::match( '' !== $lang ? $lang : Switcher::current() );
		return '' !== $match ? $match : Names::default_language();
	}
}
