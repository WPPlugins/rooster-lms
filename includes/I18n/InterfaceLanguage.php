<?php

namespace RoosterLMS\I18n;

use RoosterLMS\Admin\Home\Prefs;
use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class InterfaceLanguage {

	public const PROFILE = 'profile';

	public const SWITCHER = 'switcher';

	public const CHOICES = array( self::PROFILE, self::SWITCHER );

	public const KEY = 'admin_ui_language';

	public const PREF = Prefs::UI_LANGUAGE;

	private static bool $keeping = false;

	private static array $locales = array();

	private static bool $busy = false;

	public static function register(): void {
		add_filter( 'determine_locale', array( self::class, 'filter_locale' ), 0 );
		add_filter( 'load_translation_file', array( self::class, 'keep_screen_locale' ), PHP_INT_MAX, 3 );
		add_action( 'change_locale', array( self::class, 'after_change' ), 0 );
		add_filter( 'language_attributes', array( self::class, 'language_attributes' ), PHP_INT_MAX );
	}

	public static function language_attributes( $output ) {
		if ( ! is_string( $output ) || ! is_admin() || ! isset( $GLOBALS['wp_locale_switcher'] ) || is_locale_switched() || Switcher::switched() ) {
			return $output;
		}
		$lang = str_replace( '_', '-', (string) determine_locale() );
		return '' === $lang ? $output : (string) preg_replace( '/\blang="[^"]*"/', 'lang="' . esc_attr( $lang ) . '"', $output, 1 );
	}

	public static function after_change( $locale ): void {
		if ( isset( $GLOBALS['wp_locale_switcher'] ) && ! is_locale_switched() && ! Switcher::switched() ) {
			self::keep_screen_locale( '', '', is_string( $locale ) ? $locale : '' );
		}
	}

	public static function keep_screen_locale( $file, $domain = '', $locale = '' ) {
		if ( self::$keeping || ! is_string( $locale ) || '' === $locale || ! is_admin() || ! did_action( 'setup_theme' ) || ! class_exists( \WP_Translation_Controller::class ) ) {
			return $file;
		}
		self::$keeping = true;
		try {
			$screen     = (string) determine_locale();
			$controller = \WP_Translation_Controller::get_instance();
			if ( '' !== $screen && $screen !== $locale && $screen !== $controller->get_locale() ) {
				$controller->set_locale( $screen );
			}
		} finally {
			self::$keeping = false;
		}
		return $file;
	}

	public static function available(): bool {
		return 'none' !== Providers::current()->id();
	}

	public static function site(): string {
		$stored = get_option( Settings::OPTION, array() );
		$value  = is_array( $stored ) && is_string( $stored[ self::KEY ] ?? null ) ? strtolower( trim( $stored[ self::KEY ] ) ) : '';
		return self::PROFILE === $value ? self::PROFILE : self::SWITCHER;
	}

	public static function choice( int $user_id ): string {
		$value = $user_id > 0 ? Prefs::get( $user_id, self::PREF ) : null;
		return is_string( $value ) && in_array( $value, self::CHOICES, true ) ? $value : '';
	}

	public static function set( int $user_id, string $mode ): bool {
		return in_array( $mode, self::CHOICES, true ) && self::available() && Prefs::set( $user_id, self::PREF, $mode );
	}

	public static function mode( ?int $user_id = null ): string {
		if ( ! self::available() ) {
			return self::PROFILE;
		}
		$user_id = $user_id ?? get_current_user_id();
		$choice  = self::choice( $user_id );
		return '' !== $choice ? $choice : self::site();
	}

	public static function switcher_language(): string {
		if ( ! is_admin() || wp_doing_ajax() || self::SWITCHER !== self::mode() ) {
			return '';
		}
		return Names::match( Providers::current()->current_choice() );
	}

	public static function language(): string {
		$switcher = self::switcher_language();
		return '' !== $switcher ? $switcher : Names::admin_language();
	}

	public static function filter_locale( $locale ) {
		if ( self::$busy || ! is_admin() || wp_doing_ajax() || ! did_action( 'setup_theme' ) || ! isset( $GLOBALS['wp_locale_switcher'] ) || ! self::available() || Switcher::switched() || is_locale_switched() || get_current_user_id() <= 0 ) {
			return $locale;
		}
		self::$busy = true;
		try {
			$lang = self::switcher_language();
			if ( '' === $lang ) {
				return $locale;
			}
			if ( ! array_key_exists( $lang, self::$locales ) ) {
				self::$locales[ $lang ] = self::installed( Providers::current()->locale( $lang ) );
			}
			return '' !== self::$locales[ $lang ] ? self::$locales[ $lang ] : $locale;
		} finally {
			self::$busy = false;
		}
	}

	private static function installed( string $locale ): string {
		if ( '' === $locale || 1 !== preg_match( '/^[A-Za-z]{2,3}(_[A-Za-z0-9]{2,8})*$/', $locale ) ) {
			return '';
		}
		if ( 'en_US' === $locale || in_array( $locale, get_available_languages(), true ) ) {
			return $locale;
		}
		$base = ROOSTER_LMS_DIR . 'languages/rooster-lms-';
		if ( is_readable( $base . $locale . '.mo' ) || is_readable( $base . $locale . '.l10n.php' ) ) {
			return $locale;
		}
		$packs = wp_get_installed_translations( 'plugins' );
		return isset( $packs['rooster-lms'][ $locale ] ) ? $locale : '';
	}

	public static function reset(): void {
		self::$locales = array();
		self::$busy    = false;
		self::$keeping = false;
	}
}
