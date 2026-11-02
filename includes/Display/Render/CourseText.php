<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\CourseInfo\CourseTextKind;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CourseText {

	public const NAME = 'course-text';

	public const SHORTCODE = 'rooster_lms_course_text';

	public const KINDS = array( 'about', 'notice', 'certificate_info', 'access_devices' );

	public const SHORTCODE_ATTRS = array(
		'course'        => array( 'coursePost', 'int' ),
		'kind'          => array( 'kind', 'key' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'coursePost' => View::course_post( $raw ),
			'kind'       => View::choice( $raw, 'kind', self::KINDS ),
		) + View::heading_attributes( $raw );
	}

	public static function default_heading( string $kind ): string {
		return match ( $kind ) {
			'notice' => '',
			'certificate_info' => __( 'Certificate', 'rooster-lms' ),
			'access_devices' => __( 'Access on devices', 'rooster-lms' ),
			default => __( 'About this course', 'rooster-lms' ),
		};
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a      = self::attributes( $attributes );
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s texts show on a course page.', 'rooster-lms' ) );
		}
		$page   = CoursePage::for( $id );
		$kind   = CourseTextKind::from_field( $a['kind'] ) ?? CourseTextKind::ABOUT;
		$notice = CourseTextKind::NOTICE === $kind;
		$html   = null === $page || ( ! $notice && $page->hides_details( $viewer ) ) ? '' : trim( $page->text( $kind ) );
		if ( '' === $html ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no text of this kind yet.', 'rooster-lms' ) );
		}
		$body = $notice
			? '<div class="rooster-lms-course-notice" role="note">' . wp_kses_post( $html ) . '</div>'
			: '<div class="rooster-lms-course-text__body">' . wp_kses_post( $html ) . '</div>';
		return View::section( self::NAME, $block, $a, self::default_heading( $a['kind'] ), $body, array( 'data-kind' => $a['kind'] ) );
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
