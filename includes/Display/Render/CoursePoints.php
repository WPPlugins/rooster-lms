<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\CourseInfo\CoursePointKind;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class CoursePoints {

	public const NAME = 'course-points';

	public const SHORTCODE = 'rooster_lms_course_points';

	public const KINDS = array( 'learn', 'requirements', 'audience', 'includes' );

	public const SHORTCODE_ATTRS = array(
		'course'        => array( 'coursePost', 'int' ),
		'kind'          => array( 'kind', 'key' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
		'columns'       => array( 'columns', 'int' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'coursePost' => View::course_post( $raw ),
			'kind'       => View::choice( $raw, 'kind', self::KINDS ),
			'columns'    => max( 1, min( 2, isset( $raw['columns'] ) ? (int) $raw['columns'] : 1 ) ),
		) + View::heading_attributes( $raw );
	}

	public static function default_heading( string $kind ): string {
		return match ( $kind ) {
			'requirements' => __( 'Requirements', 'rooster-lms' ),
			'audience' => __( 'Who this course is for', 'rooster-lms' ),
			'includes' => __( 'This course includes', 'rooster-lms' ),
			default => __( 'What you\'ll learn', 'rooster-lms' ),
		};
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a      = self::attributes( $attributes );
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s points show on a course page.', 'rooster-lms' ) );
		}
		$page = CoursePage::for( $id );
		$kind = CoursePointKind::from_slug( $a['kind'] ) ?? CoursePointKind::LEARN;
		$list = null === $page || $page->hides_details( $viewer ) ? array() : $page->points_of( $kind );
		if ( array() === $list ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no points of this kind yet.', 'rooster-lms' ) );
		}
		$items = '';
		foreach ( $list as $text ) {
			$items .= '<li class="rooster-lms-points__item">' . esc_html( $text ) . '</li>';
		}
		$class = 'rooster-lms-points rooster-lms-points--' . $a['kind'] . ( 2 === $a['columns'] ? ' rooster-lms-points--2' : '' );
		return View::section( self::NAME, $block, $a, self::default_heading( $a['kind'] ), '<ul class="' . esc_attr( $class ) . '">' . $items . '</ul>', array( 'data-kind' => $a['kind'] ) );
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
