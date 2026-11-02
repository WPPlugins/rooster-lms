<?php

namespace RoosterLMS\Admin\Home;

use RoosterLMS\Admin\AdminModule;

defined( 'ABSPATH' ) || exit;

final class CreatePage {

	public const SLUG = 'rooster-lms-create';

	private static array $exists = array();

	public static function url(): string {
		return AdminModule::page_url( self::SLUG );
	}

	public static function exists(): bool {
		$user = get_current_user_id();
		if ( $user <= 0 ) {
			return false;
		}
		if ( ! isset( self::$exists[ $user ] ) ) {
			self::$exists[ $user ] = Registry::any_create();
		}
		return self::$exists[ $user ];
	}

	public static function forget(): void {
		self::$exists = array();
	}

	public function render(): void {
		if ( ! function_exists( 'rooster_admin_page_open' ) || ! function_exists( 'rooster_admin' ) ) {
			return;
		}
		rooster_admin_page_open(
			_x( 'Create', 'the Create page title', 'rooster-lms' ),
			array(
				'icon'        => 'plus',
				'description' => __( 'Everything you can add, in one place: each link opens the object\'s own add screen. Pin the ones you use to the menu bar.', 'rooster-lms' ),
				'class'       => 'rooster-lms-createpage rooster-admin-sec-rooster-lms--create',
			)
		);
		\Rooster\Admin\Markup::out( self::html() );
		rooster_admin_page_close();
	}

	public static function html(): string {
		$registry = function_exists( 'rooster_admin' ) ? rooster_admin() : null;
		$product  = null !== $registry ? $registry->product( HomeModule::PRODUCT ) : null;
		if ( null === $registry || null === $product ) {
			return '';
		}
		$user     = get_current_user_id();
		$selected = \Rooster\Admin\Personas::clean( $product, (array) \Rooster\Admin\Prefs::get( $user, \Rooster\Admin\Prefs::AUDIENCES, HomeModule::PRODUCT, array() ) );
		$entries  = array_filter( $registry->visible( HomeModule::PRODUCT ), static fn( array $e ): bool => Registry::CREATE === $e['section'] );
		$names    = Registry::groups();
		$html     = '<div class="rooster-lms-createpage__grid" id="rooster-lms-create-groups">';
		foreach ( Registry::STACKS[ Registry::CREATE ] as $stack ) {
			$cards  = '';
			$filled = false;
			foreach ( $stack as $group ) {
				$shown = 0;
				$items = '';
				foreach ( $entries as $entry ) {
					if ( $group !== $entry['group'] ) {
						continue;
					}
					$shown += \Rooster\Admin\Personas::matches( $product, (array) $entry['audiences'], $selected ) ? 1 : 0;
					$items .= \Rooster\Admin\HomePage::item( $product, $entry, $selected );
				}
				if ( '' === $items ) {
					continue;
				}
				$filled = $filled || $shown > 0;
				$cards .= rooster_admin_card_open_html( '', (string) ( $names[ $group ] ?? $group ), array( 'dom_id' => 'rooster-lms-create-' . $group, 'icon' => 'plus', 'class' => 'rooster-admin-block rooster-admin-sec-rooster-lms--create' . ( 0 === $shown ? ' is-empty' : '' ) ) )
					. '<ul class="rooster-admin-block__list">' . $items . '</ul>' . rooster_admin_card_close_html();
			}
			if ( '' !== $cards ) {
				$html .= '<div class="rooster-lms-createpage__stack"' . ( $filled ? '' : ' hidden' ) . '>' . $cards . '</div>';
			}
		}
		return $html . '</div>';
	}
}
