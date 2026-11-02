<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class CourseDetails {

	public const NAME      = 'course-details';
	public const SHORTCODE = 'rooster_lms_course_details';

	public const SHORTCODE_ATTRS = array(
		'course'        => array( 'coursePost', 'int' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
	);

	private const ICONS = array(
		'duration'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		'video'       => '<rect x="3" y="6" width="13" height="12" rx="2"/><path d="m16 10 5-3v10l-5-3"/>',
		'lectures'    => '<path d="M4 5h6a2 2 0 0 1 2 2v12a2 2 0 0 0-2-2H4z"/><path d="M20 5h-6a2 2 0 0 0-2 2v12a2 2 0 0 1 2-2h6z"/>',
		'quizzes'     => '<rect x="4" y="4" width="16" height="16" rx="3"/><path d="m8.5 12 2.5 2.5 4.5-5"/>',
		'level'       => '<path d="M5 20V12M12 20V7M19 20V4"/>',
		'certificate' => '<circle cx="12" cy="9" r="5"/><path d="m9 13.5-1.5 6.5 4.5-2.5 4.5 2.5-1.5-6.5"/>',
	);

	public static function attributes( array $raw ): array {
		return array( 'coursePost' => View::course_post( $raw ) ) + View::heading_attributes( $raw );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a      = self::attributes( $attributes );
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s details show on a course page.', 'rooster-lms' ) );
		}
		$page = CoursePage::for( $id );
		if ( null === $page || $page->hides_details( $viewer ) ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s details show on a course page.', 'rooster-lms' ) );
		}
		$course  = $page->course;
		$outline = Services::curriculum_repo()->outline( $id );
		$units   = array() === $outline->items ? array() : Services::unit_repo()->get_many( array_map( static fn( $i ): int => (int) $i->unit_id, $outline->items ) );
		$quizzes = 0;
		foreach ( $units as $unit ) {
			$quizzes += UnitType::QUIZ === $unit->type ? 1 : 0;
		}
		$lectures = count( $units ) - $quizzes;
		$rows     = array(
			'duration'    => array( __( 'Duration', 'rooster-lms' ), $course->duration_label ),
			'video'       => array( __( 'Video', 'rooster-lms' ), $course->video_duration_label ),
			'lectures'    => array( __( 'Lectures', 'rooster-lms' ), $lectures > 0 ? Format::number( $lectures ) : '' ),
			'quizzes'     => array( __( 'Quizzes', 'rooster-lms' ), $quizzes > 0 ? Format::number( $quizzes ) : '' ),
			'level'       => array( __( 'Level', 'rooster-lms' ), $page->level_label() ),
			'certificate' => array( __( 'Certificate', 'rooster-lms' ), null !== $course->certificate_tpl_id && $course->certificate_tpl_id > 0 ? __( 'Included', 'rooster-lms' ) : '' ),
		);
		$list     = '';
		foreach ( $rows as $key => list( $label, $value ) ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}
			$list .= '<li class="rooster-lms-course-details__row" data-detail="' . esc_attr( $key ) . '">'
				. '<svg class="rooster-lms-course-details__icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . self::ICONS[ $key ] . '</svg>'
				. '<span class="rooster-lms-course-details__label">' . esc_html( $label ) . '</span>'
				. '<span class="rooster-lms-course-details__value">' . esc_html( (string) $value ) . '</span></li>';
		}
		if ( '' === $list ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no details to show yet.', 'rooster-lms' ) );
		}
		return View::section( self::NAME, $block, $a, __( 'Course details', 'rooster-lms' ), '<ul class="rooster-lms-course-details__list" role="list">' . $list . '</ul>' );
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
