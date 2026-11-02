<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Markup;
use RoosterLMS\Display\View;

defined( 'ABSPATH' ) || exit;

final class CourseTabs {

	public const NAME      = 'course-tabs';
	public const SHORTCODE = 'rooster_lms_course_tabs';

	public const SHORTCODE_ATTRS = array();

	private static array $ids = array();

	public static function attributes( array $raw ): array {
		unset( $raw );
		return array();
	}

	public static function blank( string $html ): bool {
		if ( str_contains( $html, \RoosterLMS\Routing\Templates::CONTENT_MARKER ) ) {
			return false;
		}
		return '' === trim( wp_strip_all_tags( $html ) ) && ! preg_match( '/<(img|iframe|video|audio|svg|input|button|select|form)\b/i', $html );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $attributes );
		$tabs = array();
		if ( null !== $block && count( $block->inner_blocks ) > 0 ) {
			foreach ( CourseTab::split( $content ) as $tab ) {
				if ( ! self::blank( $tab[2] ) ) {
					$tabs[] = $tab;
				}
			}
		} else {
			foreach ( array(
				'curriculum' => '<!-- wp:rooster-lms/course-outline /-->',
				'faq'        => '<!-- wp:rooster-lms/faq {"showHeading":false} /-->',
				'reviews'    => '<!-- wp:rooster-lms/course-reviews {"showHeading":false} /-->',
			) as $key => $markup ) {
				$html = do_blocks( $markup );
				if ( ! self::blank( $html ) ) {
					$tabs[] = array( $key, CourseTab::label( array( 'key' => $key ) ), $html );
				}
			}
		}
		if ( array() === $tabs ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s tabs show on a course page.', 'rooster-lms' ) );
		}
		View::enqueue_script();
		if ( 1 === count( $tabs ) ) {
			return '<div ' . Markup::wrapper( self::NAME, $block, array( 'class' => 'is-single' ) ) . '>' . $tabs[0][2] . '</div>';
		}
		$nav    = '';
		$panels = '';
		foreach ( $tabs as $i => list( $key, $label, $html ) ) {
			$id               = isset( self::$ids[ $key ] ) ? $key . '-' . ( count( self::$ids ) + 1 ) : $key;
			self::$ids[ $id ] = true;
			$first            = 0 === $i;
			$nav             .= '<a class="rooster-lms-course-tabs__tab' . ( $first ? ' is-active' : '' ) . '" role="tab" id="' . esc_attr( 'tab-' . $id ) . '" href="#' . esc_attr( $id ) . '" aria-controls="' . esc_attr( $id ) . '" aria-selected="' . ( $first ? 'true' : 'false' ) . '"' . ( $first ? '' : ' tabindex="-1"' ) . '>' . esc_html( $label ) . '</a>';
			$panels          .= '<section class="rooster-lms-course-tabs__panel' . ( $first ? ' is-active' : '' ) . '" role="tabpanel" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( 'tab-' . $id ) . '" tabindex="0" data-tab="' . esc_attr( $key ) . '">' . $html . '</section>';
		}
		return '<div ' . Markup::wrapper( self::NAME, $block, array( 'data-rl-tabs' => '' ) ) . '>'
			. '<div class="rooster-lms-course-tabs__nav" role="tablist" aria-label="' . esc_attr__( 'Course sections', 'rooster-lms' ) . '">' . $nav . '</div>'
			. $panels . '</div>';
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}

	public static function forget(): void {
		self::$ids = array();
	}
}
