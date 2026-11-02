<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;
use RoosterLMS\I18n\TextObject;

defined( 'ABSPATH' ) || exit;

final class CourseHeader {

	public const NAME = 'course-header';

	public const SHORTCODE = 'rooster_lms_course_header';

	public const SHORTCODE_ATTRS = array(
		'course'         => array( 'coursePost', 'int' ),
		'show_badge'     => array( 'showBadge', 'bool' ),
		'show_featured'  => array( 'showFeatured', 'bool' ),
		'show_level'     => array( 'showLevel', 'bool' ),
		'show_durations' => array( 'showDurations', 'bool' ),
		'show_rating'    => array( 'showRating', 'bool' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'coursePost'    => View::course_post( $raw ),
			'showBadge'     => View::flag( $raw, 'showBadge', true ),
			'showFeatured'  => View::flag( $raw, 'showFeatured', true ),
			'showLevel'     => View::flag( $raw, 'showLevel', true ),
			'showDurations' => View::flag( $raw, 'showDurations', true ),
			'showRating'    => View::flag( $raw, 'showRating', true ),
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a      = self::attributes( $attributes );
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course facts show on a course page.', 'rooster-lms' ) );
		}
		$page = CoursePage::for( $id );
		if ( null === $page ) {
			return '';
		}
		$course = $page->course;
		$lang   = Names::display_language();
		$items  = '';
		if ( $a['showBadge'] ) {
			$badge = $page->badge_now( $lang );
			if ( null !== $badge ) {
				$items .= '<li class="rooster-lms-course-facts__badge">' . View::badge( $badge ) . '</li>';
			}
		}
		if ( $a['showFeatured'] && $course->is_featured ) {
			$items .= '<li class="rooster-lms-course-facts__featured">' . View::featured() . '</li>';
		}
		if ( $a['showLevel'] ) {
			$level = $page->level_label( $lang );
			if ( '' !== $level ) {
				$items .= self::fact( 'level', __( 'Level', 'rooster-lms' ), $level );
			}
		}
		if ( $a['showDurations'] ) {
			$labels = array();
			foreach ( array( 'duration_label', 'video_duration_label' ) as $key ) {
				if ( '' !== $course->$key ) {
					$labels[ $key ] = $course->$key;
				}
			}
			$labels = array() === $labels ? array() : Services::strings()->translate_fields( TextObject::COURSE, $id, $labels, $lang );
			if ( '' !== ( $labels['duration_label'] ?? '' ) ) {
				$items .= self::fact( 'duration', __( 'Duration', 'rooster-lms' ), $labels['duration_label'] );
			}
			if ( '' !== ( $labels['video_duration_label'] ?? '' ) ) {
				$items .= self::fact( 'video', __( 'Video', 'rooster-lms' ), $labels['video_duration_label'] );
			}
		}
		if ( $a['showRating'] && $page->rating_count > 0 && $page->reviews_on() ) {
			$line = View::rating_line( $page->rating_avg, $page->rating_count );
			if ( '' !== $line ) {
				$items .= '<li class="rooster-lms-course-facts__rating">' . $line . '</li>';
			}
		}
		if ( '' === $items ) {
			return View::editor_empty( self::NAME, $block, __( 'This course has no level, badge, duration or rating yet.', 'rooster-lms' ) );
		}
		View::enqueue();
		return '<div ' . \RoosterLMS\Blocks\Markup::wrapper( self::NAME, $block, array( 'data-course' => $id ) ) . '><ul class="rooster-lms-course-facts">' . $items . '</ul></div>';
	}

	private static function fact( string $key, string $label, string $value ): string {
		return '<li class="rooster-lms-course-facts__' . esc_attr( $key ) . '"><span class="rooster-lms-course-facts__label">' . esc_html( $label ) . '</span> <span class="rooster-lms-course-facts__value">' . esc_html( $value ) . '</span></li>';
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
