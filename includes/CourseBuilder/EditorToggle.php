<?php

namespace RoosterLMS\CourseBuilder;

defined( 'ABSPATH' ) || exit;

final class EditorToggle {

	public const TIP_ID = 'rooster-lms-editor-pref-tip';

	public static function html( int $user_id ): string {
		if ( ! EditorPreference::may_choose( $user_id ) ) {
			return '';
		}
		$on   = EditorPreference::DESIGNER === EditorPreference::for_user( $user_id );
		$tip  = self::tip();
		$open = '<div class="rooster-lms-editor-pref" data-rl-editor-pref="" data-rl-on="' . esc_attr__( 'Saved: courses, lessons and quizzes now open in the Rooster LMS Designer.', 'rooster-lms' ) . '" data-rl-off="' . esc_attr__( 'Saved: courses, lessons and quizzes now open in the block editor.', 'rooster-lms' ) . '">';
		$kit  = \RoosterLMS\UI\Ui::kit_toggle( '', $on, array( 'id' => 'rooster-lms-editor-toggle', 'label' => _x( 'Designer', 'the menu bar switch: open courses in the Rooster LMS Designer', 'rooster-lms' ), 'tip' => $tip, 'attrs' => array( 'data-rl-editor-toggle' => '' ) ) );
		if ( null !== $kit ) {
			return $open . $kit . '</div>';
		}
		$html = '<div class="rooster-lms-editor-pref" data-rl-editor-pref="" data-rl-on="' . esc_attr__( 'Saved: courses, lessons and quizzes now open in the Rooster LMS Designer.', 'rooster-lms' ) . '" data-rl-off="' . esc_attr__( 'Saved: courses, lessons and quizzes now open in the block editor.', 'rooster-lms' ) . '">'
			. '<label class="rooster-lms-toggle rooster-lms-toggle--sm" data-rl-tip="' . esc_attr( $tip ) . '">'
			. '<input class="rooster-lms-toggle__input" type="checkbox" role="switch" data-rl-editor-toggle="" aria-describedby="' . esc_attr( self::TIP_ID ) . '"' . ( $on ? ' checked="checked"' : '' ) . ' />'
			. '<span class="rooster-lms-toggle__label">' . esc_html_x( 'Designer', 'the menu bar switch: open courses in the Rooster LMS Designer', 'rooster-lms' ) . '</span></label>'
			. '<span class="screen-reader-text" id="' . esc_attr( self::TIP_ID ) . '">' . esc_html( $tip ) . '</span></div>';
		return $html;
	}

	public static function tip(): string {
		$site = EditorPreference::DESIGNER === EditorPreference::site() ? __( 'the Rooster LMS Designer', 'rooster-lms' ) : __( 'the block editor', 'rooster-lms' );
		/* translators: %s: the site's default editor, "the Rooster LMS Designer" or "the block editor". */
		return sprintf( __( 'Open courses, lessons and quizzes in the Rooster LMS Designer (on) or the block editor (off). Your choice; the site\'s default is %s.', 'rooster-lms' ), $site );
	}
}
