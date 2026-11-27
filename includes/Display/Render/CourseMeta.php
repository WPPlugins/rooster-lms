<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Data\Db;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class CourseMeta {

	public const NAME      = 'course-meta';
	public const SHORTCODE = 'rooster_lms_course_meta';

	public const SHORTCODE_ATTRS = array(
		'course'          => array( 'coursePost', 'int' ),
		'show_instructor' => array( 'showInstructor', 'bool' ),
		'show_learners'   => array( 'showLearners', 'bool' ),
		'show_rating'     => array( 'showRating', 'bool' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'coursePost'     => View::course_post( $raw ),
			'showInstructor' => View::flag( $raw, 'showInstructor', true ),
			'showLearners'   => View::flag( $raw, 'showLearners', true ),
			'showRating'     => View::flag( $raw, 'showRating', true ),
		);
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a  = self::attributes( $attributes );
		$id = Context::course_id( $a, $block );
		if ( $id <= 0 || ! Services::gate()->can_view_course( get_current_user_id(), $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s instructor, learners and rating show on a course page.', 'rooster-lms' ) );
		}
		$items = array();
		$page = \RoosterLMS\Display\CoursePage::for( $id );
		if ( $a['showInstructor'] ) {
			$user = null === $page ? 0 : $page->principal;
			$who  = $user > 0 ? get_userdata( $user ) : false;
			if ( $who instanceof \WP_User ) {
				$items[] = '<div class="rooster-lms-course-meta__item rooster-lms-course-meta__instructor">'
					. \RoosterLMS\UI\Avatar::html( $who->ID, 40, 'rooster-lms-course-meta__avatar', false )
					. '<span class="rooster-lms-course-meta__text"><span class="rooster-lms-course-meta__label">' . esc_html__( 'Instructor', 'rooster-lms' ) . '</span>'
					. '<span class="rooster-lms-course-meta__value">' . esc_html( $who->display_name ) . '</span></span></div>';
			}
		}
		if ( $a['showLearners'] ) {
			$n       = null === $page ? 0 : $page->learners;
			$items[] = '<div class="rooster-lms-course-meta__item rooster-lms-course-meta__learners"><span class="rooster-lms-course-meta__text">'
				. '<span class="rooster-lms-course-meta__value">' . esc_html( Format::number( $n ) ) . '</span>'
				. '<span class="rooster-lms-course-meta__label">' . esc_html( _n( 'Learner enrolled', 'Learners enrolled', $n, 'rooster-lms' ) ) . '</span></span></div>';
		}
		if ( $a['showRating'] ) {
			$count   = null === $page ? 0 : $page->rating_count;
			$avg     = (float) ( $page->rating_avg ?? 0.0 );
			$items[] = '<div class="rooster-lms-course-meta__item rooster-lms-course-meta__rating"><span class="rooster-lms-course-meta__text">'
				. '<span class="rooster-lms-course-meta__value">' . View::stars( $avg, 'sm' ) . ' <span class="rooster-lms-course-meta__count" aria-hidden="true">' . esc_html( Format::number( $count ) ) . '</span></span>'
				/* translators: %s: number of reviews. */
				. '<a class="rooster-lms-course-meta__label" href="#reviews">' . esc_html( sprintf( _n( '%s review', '%s reviews', $count, 'rooster-lms' ), Format::number( $count ) ) ) . '</a></span></div>';
		}
		if ( array() === $items ) {
			return View::editor_empty( self::NAME, $block, __( 'Nothing to show for this course yet.', 'rooster-lms' ) );
		}
		View::enqueue();
		return '<div ' . \RoosterLMS\Blocks\Markup::wrapper( self::NAME, $block ) . '>' . implode( '', $items ) . '</div>';
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
