<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Community\ReviewState;
use RoosterLMS\Data\Db;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class CourseReviews {

	public const NAME = 'course-reviews';

	public const SHORTCODE = 'rooster_lms_course_reviews';

	public const SHOWS = array( 'all', 'summary', 'list' );

	public const PAGE_ARG = 'rl_rpage';

	public const SHORTCODE_ATTRS = array(
		'course'        => array( 'coursePost', 'int' ),
		'show'          => array( 'show', 'key' ),
		'per_page'      => array( 'perPage', 'int' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
	);

	public static function attributes( array $raw ): array {
		return array(
			'coursePost' => View::course_post( $raw ),
			'show'       => View::choice( $raw, 'show', self::SHOWS ),
			'perPage'    => max( 1, min( 50, isset( $raw['perPage'] ) ? (int) $raw['perPage'] : 5 ) ),
			'showEmpty'  => View::flag( $raw, 'showEmpty', false ),
		) + View::heading_attributes( $raw );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a      = self::attributes( $attributes );
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The course\'s reviews show on a course page.', 'rooster-lms' ) );
		}
		$page = CoursePage::for( $id );
		if ( null !== $page && 0 === $page->approved() && $a['showEmpty'] && $page->reviews_on() && ! $page->hides_details( $viewer ) ) {
			return View::section( self::NAME, $block, $a, __( 'Reviews', 'rooster-lms' ), '<p class="rooster-lms-course-reviews__empty">' . esc_html__( 'No reviews yet.', 'rooster-lms' ) . '</p>', array( 'data-total' => 0 ) );
		}
		if ( null === $page || 0 === $page->approved() ) {
			return View::editor_empty( self::NAME, $block, __( 'No reviews yet.', 'rooster-lms' ) );
		}
		if ( ! $page->reviews_on() || $page->hides_details( $viewer ) ) {
			return View::editor_empty( self::NAME, $block, __( 'Reviews are off for this course.', 'rooster-lms' ) );
		}
		$total = $page->approved();
		$body  = '';
		if ( 'list' !== $a['show'] ) {
			$body .= self::summary( $page );
		}
		if ( 'summary' !== $a['show'] ) {
			$body .= self::reviews( $id, $total, $a );
		}
		return View::section( self::NAME, $block, $a, __( 'Reviews', 'rooster-lms' ), $body, array( 'data-total' => $total ) );
	}

	private static function summary( CoursePage $page ): string {
		$total = $page->approved();
		if ( 0 === $total ) {
			return '';
		}
		$average = null !== $page->rating_avg ? $page->rating_avg : array_sum( array_map( static fn( int $star, int $n ): int => $star * $n, array_keys( $page->distribution ), $page->distribution ) ) / $total;
		$bars    = '';
		for ( $star = 5; $star >= 1; $star-- ) {
			$n       = (int) ( $page->distribution[ $star ] ?? 0 );
			$percent = (int) round( 100 * $n / $total );
			/* translators: 1: number of stars, 2: number of reviews, 3: their share in percent. */
			$label = sprintf( _n( '%1$s star: %2$s review (%3$s)', '%1$s stars: %2$s reviews (%3$s)', $star, 'rooster-lms' ), Format::number( $star ), Format::number( $n ), Format::percent( $percent ) );
			$bars .= '<li class="rooster-lms-reviews__bar" data-star="' . esc_attr( (string) $star ) . '" data-count="' . esc_attr( (string) $n ) . '">'
				. '<span class="rooster-lms-reviews__bar-label" aria-hidden="true">' . esc_html( Format::number( $star ) ) . '<span class="rooster-lms-reviews__bar-star">&#9733;</span></span>'
				. '<span class="rooster-lms-reviews__bar-track" role="img" aria-label="' . esc_attr( $label ) . '"><span class="rooster-lms-reviews__bar-fill" style="' . esc_attr( '--rl-reviews-share:' . $percent . '%' ) . '"></span></span>'
				. '<span class="rooster-lms-reviews__bar-count" aria-hidden="true">' . esc_html( Format::number( $n ) ) . '</span></li>';
		}
		/* translators: %s: number of reviews. */
		$count = sprintf( _n( '%s review', '%s reviews', $total, 'rooster-lms' ), Format::number( $total ) );
		return '<div class="rooster-lms-reviews__summary" data-average="' . esc_attr( number_format( (float) $average, 2, '.', '' ) ) . '">'
			. '<div class="rooster-lms-reviews__score"><span class="rooster-lms-reviews__average">' . esc_html( View::decimal( (float) $average ) ) . '</span>'
			. View::stars( (float) $average, 'lg' ) . '<span class="rooster-lms-reviews__count">' . esc_html( $count ) . '</span></div>'
			. '<ul class="rooster-lms-reviews__bars">' . $bars . '</ul></div>';
	}

	private static function reviews( int $course_id, int $total, array $a ): string {
		if ( 0 === $total ) {
			return '';
		}
		$per   = (int) $a['perPage'];
		$pages = (int) ceil( $total / $per );
		$page  = max( 1, min( $pages, Request::int( self::PAGE_ARG ) ) );
		global $wpdb;
		$rows  = Db::rows(

				'SELECT r.id, r.rating, r.title, r.body, r.reply, r.created_at, u.display_name FROM %i r LEFT JOIN %i u ON u.ID = r.user_id WHERE r.course_id = %d AND r.state = %d ORDER BY r.created_at DESC, r.id DESC LIMIT %d OFFSET %d',
				Db::table( 'course_reviews' ),
				$wpdb->users,
				$course_id,
				ReviewState::APPROVED->value,
				$per,
				( $page - 1 ) * $per

		);
		$items = '';
		foreach ( $rows as $row ) {
			$author = trim( (string) ( $row['display_name'] ?? '' ) );
			$author = '' !== $author ? $author : __( 'A learner', 'rooster-lms' );
			$title  = trim( (string) $row['title'] );
			$reply  = trim( (string) ( $row['reply'] ?? '' ) );
			$items .= '<li class="rooster-lms-review" data-review="' . esc_attr( (string) $row['id'] ) . '" data-rating="' . esc_attr( (string) (int) $row['rating'] ) . '">'
				. '<div class="rooster-lms-review__head">' . View::stars( (float) $row['rating'], 'sm' )
				. '<span class="rooster-lms-review__author">' . esc_html( $author ) . '</span>'
				. '<time class="rooster-lms-review__date" datetime="' . esc_attr( gmdate( 'c', (int) strtotime( (string) $row['created_at'] . ' UTC' ) ) ) . '">' . esc_html( Format::date( (string) $row['created_at'] ) ) . '</time></div>'
				. ( '' !== $title ? '<p class="rooster-lms-review__title">' . esc_html( $title ) . '</p>' : '' )
				. '<div class="rooster-lms-review__body">' . wpautop( esc_html( (string) $row['body'] ) ) . '</div>'
				. ( '' !== $reply ? '<div class="rooster-lms-review__reply"><p class="rooster-lms-review__reply-label">' . esc_html__( 'Reply from the course team', 'rooster-lms' ) . '</p>' . wpautop( esc_html( $reply ) ) . '</div>' : '' )
				. '</li>';
		}
		return '<ul class="rooster-lms-reviews__list">' . $items . '</ul>' . self::pager( $page, $pages );
	}

	private static function pager( int $current, int $pages ): string {
		if ( $pages <= 1 ) {
			return '';
		}
		$items = '';
		foreach ( Markup::page_numbers( $current, $pages ) as $n ) {
			if ( 0 === (int) $n ) {
				$items .= '<li class="rooster-lms-pager__gap" aria-hidden="true">&hellip;</li>';
				continue;
			}
			$items .= (int) $n === $current
				? '<li class="rooster-lms-pager__item"><span class="rooster-lms-pager__current" aria-current="page">' . esc_html( Format::number( (int) $n ) ) . '</span></li>'
				: '<li class="rooster-lms-pager__item"><a class="rooster-lms-pager__link" href="' . esc_url( 1 === (int) $n ? Request::url( array(), array( self::PAGE_ARG ) ) : Request::url( array( self::PAGE_ARG => (int) $n ) ) ) . '">' . esc_html( Format::number( (int) $n ) ) . '</a></li>';
		}
		return '<nav class="rooster-lms-pager" aria-label="' . esc_attr__( 'Review pages', 'rooster-lms' ) . '"><ul class="rooster-lms-pager__list">' . $items . '</ul></nav>';
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
