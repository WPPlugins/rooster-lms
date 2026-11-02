<?php

namespace RoosterLMS\CourseBuilder;

use RoosterLMS\Admin\AdminModule;
use RoosterLMS\Core\Settings;

defined( 'ABSPATH' ) || exit;

final class EditorSettings {

	public const SECTION = 'rooster_lms_editing';

	public const KEY = 'default_editor';

	public const FIELD_ID = 'rooster-lms-default-editor';

	public const FOLD = 'designer_fold_menu';

	public const FOLD_ID = 'rooster-lms-designer-fold-menu';

	public static function admin_init(): void {
		$page = AdminModule::SETTINGS_SLUG;
		add_settings_section( self::SECTION, __( 'Course editing', 'rooster-lms' ), '__return_false', $page );
		add_settings_field(
			'rooster_lms_' . self::KEY,
			__( 'Open courses, lessons and quizzes in', 'rooster-lms' ),
			array( self::class, 'field' ),
			$page,
			self::SECTION,
			array( 'label_for' => self::FIELD_ID )
		);
		add_settings_field(
			'rooster_lms_' . self::FOLD,
			__( 'Admin menu in the Designer', 'rooster-lms' ),
			array( self::class, 'fold_field' ),
			$page,
			self::SECTION,
			array( 'label_for' => self::FOLD_ID )
		);
		self::place( $page );
	}

	public static function choices(): array {
		return array(
			EditorPreference::DESIGNER => __( 'Rooster LMS Designer', 'rooster-lms' ),
			EditorPreference::BLOCK    => __( 'Block editor', 'rooster-lms' ),
		);
	}

	public static function field(): void {
		$value = EditorPreference::site();
		printf( '<select id="%1$s" name="%2$s[%3$s]" class="%4$s" aria-describedby="%1$s-help">', esc_attr( self::FIELD_ID ), esc_attr( Settings::OPTION ), esc_attr( self::KEY ), esc_attr( \RoosterLMS\UI\Ui::select_class() ) );
		foreach ( self::choices() as $option => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $option ), selected( $value, $option, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<p class="description" id="' . esc_attr( self::FIELD_ID ) . '-help">' . esc_html__( 'The title and "Edit" in the lists of courses, lessons and quizzes, the admin bar\'s edit link and the row actions open this editor; the other one stays one click away beside it. Each person can choose otherwise with the "Designer" switch in the menu bar.', 'rooster-lms' ) . '</p>';
		if ( ! EditorSwitch::available() ) {
			echo '<p class="description rooster-lms-warning">' . esc_html__( 'The Designer is not built on this site, so everything opens in the block editor for now.', 'rooster-lms' ) . '</p>';
		}
	}

	public static function fold_field(): void {
		$kit = \RoosterLMS\UI\Ui::kit_toggle( Settings::OPTION . '[' . self::FOLD . ']', true === Settings::get( self::FOLD ), array( 'id' => self::FOLD_ID, 'help' => true, 'label' => __( 'Fold the admin menu to its icons while the Designer is open', 'rooster-lms' ) ) );
		if ( null !== $kit ) {
			echo wp_kses( $kit, \RoosterLMS\UI\Kses::admin() );
		} else {
			printf(
				'<input type="hidden" name="%1$s[%2$s]" value="0" /><label class="rooster-lms-toggle"><input class="rooster-lms-toggle__input" type="checkbox" role="switch" id="%3$s" name="%1$s[%2$s]" value="1" aria-describedby="%3$s-help"%4$s /> <span class="rooster-lms-toggle__label">%5$s</span></label>',
				esc_attr( Settings::OPTION ),
				esc_attr( self::FOLD ),
				esc_attr( self::FOLD_ID ),
				checked( true === Settings::get( self::FOLD ), true, false ),
				esc_html__( 'Fold the admin menu to its icons while the Designer is open', 'rooster-lms' )
			);
		}
		echo '<p class="description" id="' . esc_attr( self::FOLD_ID ) . '-help">' . esc_html__( 'More room for the curriculum and the editor. On every other screen the menu stays as each person keeps it.', 'rooster-lms' ) . '</p>';
	}

	private static function place( string $page ): void {
		global $wp_settings_sections;
		$sections = (array) ( $wp_settings_sections[ $page ] ?? array() );
		if ( ! isset( $sections[ self::SECTION ] ) ) {
			return;
		}
		$ours = $sections[ self::SECTION ];
		unset( $sections[ self::SECTION ] );
		$out = array();
		foreach ( $sections as $id => $section ) {
			$out[ $id ] = $section;
			if ( \RoosterLMS\Admin\SettingsPage::SECTION === $id ) {
				$out[ self::SECTION ] = $ours;
			}
		}
		if ( ! isset( $out[ self::SECTION ] ) ) {
			$out[ self::SECTION ] = $ours;
		}
		$wp_settings_sections[ $page ] = $out; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the order of our own sections.
	}
}
