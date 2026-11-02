<?php

namespace RoosterLMS\I18n;

defined( 'ABSPATH' ) || exit;

final class Providers {

	private static ?Provider $current = null;

	public static function register(): void {
		add_action( 'plugins_loaded', array( self::class, 'reset' ), 20 );
		InterfaceLanguage::register();
		LocoScripts::register();
		LanguagePacks::register();
		add_action( 'wpml_language_has_switched', array( Format::class, 'ensure_locale' ), PHP_INT_MAX, 0 );
		add_action( 'admin_init', array( Strings::class, 'maybe_migrate' ) );
		add_action( 'load-languages_page_mlang_strings', static fn() => \RoosterLMS\Domain\Services::strings()->register_all() );
		add_action(
			'rooster_lms_import_finished',
			static function ( $run_id = 0, $source = '', $state = '' ): void {
				if ( 'done' === $state && self::current()->supports_strings() ) {
					\RoosterLMS\Domain\Services::strings()->migrate_to_plugin();
				}
			},
			10,
			3
		);
	}

	public static function current(): Provider {
		if ( null === self::$current ) {
			self::$current = self::detect();
		}
		return self::$current;
	}

	public static function reset(): void {
		self::$current = null;
	}

	public static function set( ?Provider $provider ): void {
		self::$current = $provider;
	}

	private static function detect(): Provider {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) && has_filter( 'wpml_element_trid' ) ) {
			return new WpmlProvider();
		}
		if ( defined( 'POLYLANG_VERSION' ) && function_exists( 'pll_get_post_translations' ) ) {
			return new PolylangProvider();
		}
		return new NoneProvider();
	}
}
