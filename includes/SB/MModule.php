<?php

namespace RoosterLMS\SB;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Admin\Request;
use RoosterLMS\Admin\Structure\BuilderLink;
use RoosterLMS\Admin\Structure\Pickers;
use RoosterLMS\Core\Settings;
use RoosterLMS\UI\Looks;

defined( 'ABSPATH' ) || exit;

final class MModule {

	private static bool $registered = false;

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'admin_init', array( self::class, 'open_builder' ) );
		add_action( 'admin_init', array( self::class, 'settings_field' ), 20 );
	}

	public static function builder_target(): string {
		if ( AdminModule::UNITS_SLUG !== Request::page() || 1 !== Request::int( 'builder' ) ) {
			return '';
		}
		$org = Request::int( 'org' );
		$org = $org > 0 ? $org : Pickers::only_org();
		return BuilderLink::available( $org ) ? BuilderLink::url( $org ) : '';
	}

	public static function open_builder(): void {
		$url = self::builder_target();
		if ( '' !== $url && wp_safe_redirect( \RoosterLMS\Admin\View::sign( $url ) ) ) {
			exit;
		}
	}

	public static function settings_field(): void {
		add_settings_field(
			'rooster_lms_ui_look',
			_x( 'Look', 'UI template', 'rooster-lms' ),
			array( self::class, 'look_field' ),
			AdminModule::SETTINGS_SLUG,
			'rooster_lms_appearance',
			array(
				'label_for' => 'rooster-lms-ui-look',
				'help'      => array( self::class, 'help' ),
			)
		);
	}

	public static function help(): array {
		return array( 'help' => __( 'The look of the organisation portal for everyone whose organisation or unit has not chosen one. Organisations choose theirs in the structure builder.', 'rooster-lms' ) );
	}

	public static function look_field(): void {
		$current = (string) Settings::get( 'ui_look' );
		echo '<select id="rooster-lms-ui-look" name="' . esc_attr( Settings::OPTION ) . '[ui_look]" class="' . esc_attr( \RoosterLMS\UI\Ui::select_class() ) . '">';
		foreach ( Looks::all() as $key => $look ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $current, $key, false ) . '>' . esc_html( $look['label'] ) . '</option>';
		}
		if ( ! Looks::exists( $current ) ) {
			echo '<option value="' . esc_attr( $current ) . '" selected>' . esc_html( $current ) . '</option>';
		}
		echo '</select>';
	}
}
