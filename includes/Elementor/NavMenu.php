<?php

namespace RoosterLMS\Elementor;

use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Providers;
use RoosterLMS\I18n\Switcher;

defined( 'ABSPATH' ) || exit;

final class NavMenu {

	public const BREAKPOINTS = array( 'mobile', 'tablet', 'none' );

	public const LAYOUTS = array( 'dropdown', 'offcanvas' );

	public const ALIGNS = array( 'start', 'center', 'end', 'stretch' );

	public const TOGGLE_ALIGNS = array( 'end', 'center', 'start' );

	public const MAX_ITEMS = 200;

	private static int $count = 0;

	public static function options(): array {
		$out = array( '0' => __( 'Choose a menu', 'rooster-lms' ) );
		foreach ( wp_get_nav_menus() as $menu ) {
			if ( $menu instanceof \WP_Term ) {
				$out[ (string) $menu->term_id ] = $menu->name;
			}
		}
		return $out;
	}

	public static function menu_in_language( int $menu_id ): int {
		if ( $menu_id <= 0 ) {
			return 0;
		}
		$lang = Switcher::current();
		foreach ( Providers::current()->term_translations( $menu_id ) as $code => $translation ) {
			if ( (int) $translation > 0 && Language::normalize( (string) $code ) === $lang ) {
				return (int) $translation;
			}
		}
		return $menu_id;
	}

	public static function render( array $settings ): string {
		$menu_id = isset( $settings['menu'] ) && is_numeric( $settings['menu'] ) ? (int) $settings['menu'] : 0;
		$menu_id = self::menu_in_language( $menu_id );
		$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;
		if ( ! $menu instanceof \WP_Term ) {
			return current_user_can( 'edit_theme_options' )
				? '<div class="rooster-lms rooster-lms-menu"><p class="rooster-lms-notice rooster-lms-notice--info">' . esc_html__( 'Choose a menu in the widget\'s settings.', 'rooster-lms' ) . '</p></div>'
				: '';
		}
		$pick       = static fn( string $key, array $allowed ): string => isset( $settings[ $key ] ) && in_array( $settings[ $key ], $allowed, true ) ? (string) $settings[ $key ] : $allowed[0];
		$breakpoint = $pick( 'breakpoint', self::BREAKPOINTS );
		$layout     = $pick( 'mobileLayout', self::LAYOUTS );
		$align      = $pick( 'align', self::ALIGNS );
		$toggle_at  = $pick( 'toggleAlign', self::TOGGLE_ALIGNS );
		$label      = isset( $settings['menuLabel'] ) && is_scalar( $settings['menuLabel'] ) ? trim( sanitize_text_field( (string) $settings['menuLabel'] ) ) : '';
		$label      = '' !== $label ? $label : $menu->name;
		++self::$count;
		$id    = 'rooster-lms-menu-' . self::$count;
		$items = wp_nav_menu(
			array(
				'menu'            => $menu,
				'container'       => false,
				'echo'            => false,
				'fallback_cb'     => false,
				'depth'           => 3,
				'items_wrap'      => '%3$s',
				'walker'          => new MenuWalker( $id ),
				'rooster_lms'     => true,
				'theme_location'  => '',
				'item_spacing'    => 'discard',
				'menu_class'      => '',
				'menu_id'         => '',
				'container_class' => '',
			)
		);
		if ( ! is_string( $items ) || '' === trim( $items ) ) {
			return '';
		}
		$toggle = '';
		if ( 'none' !== $breakpoint ) {
			$toggle = '<button type="button" class="rooster-lms-menu__toggle" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '-list">'
				. '<span class="rooster-lms-menu__bars" aria-hidden="true"></span>'
				. '<span class="screen-reader-text">' . esc_html__( 'Menu', 'rooster-lms' ) . '</span></button>';
		}
		$close   = 'offcanvas' === $layout && 'none' !== $breakpoint
			? '<li class="rooster-lms-menu__close-item"><button type="button" class="rooster-lms-menu__close">' . CourseSearch::icon( 'close' ) . '<span class="screen-reader-text">' . esc_html__( 'Close the menu', 'rooster-lms' ) . '</span></button></li>'
			: '';
		$classes = 'rooster-lms rooster-lms-menu rooster-lms-menu--bp-' . $breakpoint . ' rooster-lms-menu--' . $layout . ' rooster-lms-menu--align-' . $align . ' rooster-lms-menu--toggle-' . $toggle_at;
		return '<div class="' . esc_attr( $classes ) . '" id="' . esc_attr( $id ) . '" data-rl-menu>'
			. $toggle
			. '<div class="rooster-lms-menu__nav" role="navigation" aria-label="' . esc_attr( $label ) . '">'
			. '<ul class="rooster-lms-menu__list" id="' . esc_attr( $id ) . '-list">' . $close . $items . '</ul>'
			. '</div></div>';
	}
}
