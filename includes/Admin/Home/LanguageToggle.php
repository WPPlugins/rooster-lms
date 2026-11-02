<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Admin\TranslationLinks;
use RoosterLMS\I18n\InterfaceLanguage;

defined( 'ABSPATH' ) || exit;

final class LanguageToggle {

	public const TIP_ID = 'rooster-lms-lang-pref-tip';

	public static function html( int $user_id ): string {
		if ( $user_id <= 0 || ! InterfaceLanguage::available() ) {
			return '';
		}
		$on     = InterfaceLanguage::SWITCHER === InterfaceLanguage::mode( $user_id );
		$tip    = self::tip();
		$plugin = self::plugin();
		$label = $plugin;
		$kit   = \RoosterLMS\UI\Ui::kit_toggle( '', $on, array( 'id' => 'rooster-lms-lang-toggle', 'label' => $label, 'tip' => $tip, 'attrs' => array( 'data-rl-lang-toggle' => '' ) ) );
		if ( null !== $kit ) {
			return '<div class="rooster-lms-editor-pref rooster-lms-lang-pref" data-rl-lang-pref="">' . $kit . '</div>';
		}
		return '<div class="rooster-lms-editor-pref rooster-lms-lang-pref" data-rl-lang-pref="">'
			. '<label class="rooster-lms-toggle rooster-lms-toggle--sm" data-rl-tip="' . esc_attr( $tip ) . '">'
			. '<input class="rooster-lms-toggle__input" type="checkbox" role="switch" data-rl-lang-toggle="" aria-describedby="' . esc_attr( self::TIP_ID ) . '"' . ( $on ? ' checked="checked"' : '' ) . ' />'
			. '<span class="rooster-lms-toggle__label">' . esc_html( $label ) . '</span></label>'
			. '<span class="screen-reader-text" id="' . esc_attr( self::TIP_ID ) . '">' . esc_html( $tip ) . '</span></div>';
	}

	public static function tip(): string {
		$site = InterfaceLanguage::SWITCHER === InterfaceLanguage::site() ? __( 'the admin bar\'s language', 'rooster-lms' ) : __( 'each user\'s own language', 'rooster-lms' );
		/* translators: 1: the active translation plugin, WPML or Polylang; 2: the site's default, "the admin bar's language" or "each user's own language". */
		return sprintf( __( 'Show Rooster LMS in the language chosen in the %1$s admin bar (on) or in your own WordPress language (off); the page reloads. Your choice; the site\'s default is %2$s.', 'rooster-lms' ), self::plugin(), $site );
	}

	private static function plugin(): string {
		$name = TranslationLinks::plugin_name();
		return '' !== $name ? $name : ucfirst( \RoosterLMS\I18n\Providers::current()->id() );
	}
}
