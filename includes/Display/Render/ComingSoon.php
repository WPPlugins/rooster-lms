<?php

namespace RoosterLMS\Display\Render;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Community\CommunitySettings;
use RoosterLMS\Core\Clock;
use RoosterLMS\CourseInfo\ComingSoonFlag;
use RoosterLMS\CourseInfo\CourseTextKind;
use RoosterLMS\Display\CoursePage;
use RoosterLMS\Display\View;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class ComingSoon {

	public const NAME = 'course-coming-soon';

	public const SHORTCODE = 'rooster_lms_coming_soon';

	public const SHOWS = array( 'all', 'countdown', 'message', 'waitlist' );

	public const SHORTCODE_ATTRS = array(
		'course'        => array( 'coursePost', 'int' ),
		'show'          => array( 'show', 'key' ),
		'until'         => array( 'until', 'text' ),
		'heading'       => array( 'heading', 'text' ),
		'show_heading'  => array( 'showHeading', 'bool' ),
		'heading_level' => array( 'headingLevel', 'int' ),
	);

	public static function attributes( array $raw ): array {
		$until = isset( $raw['until'] ) && is_string( $raw['until'] ) ? trim( $raw['until'] ) : '';
		return array(
			'coursePost'  => View::course_post( $raw ),
			'show'        => View::choice( $raw, 'show', self::SHOWS ),
			'until'       => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $until ) ? $until : '',
			'showHeading' => View::flag( $raw, 'showHeading', false ),
		) + View::heading_attributes( array( 'showHeading' => View::flag( $raw, 'showHeading', false ) ) + $raw );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a = self::attributes( $attributes );
		if ( '' !== $a['until'] ) {
			$ms = self::site_ms( $a['until'] );
			if ( null === $ms ) {
				return '';
			}
			return View::section( self::NAME, $block, $a, '', self::body( '', self::countdown( $ms ) ), array( 'class' => 'is-countdown-only' ) );
		}
		$id     = Context::course_id( $a, $block );
		$viewer = get_current_user_id();
		if ( $id <= 0 || ! Services::gate()->can_view_course( $viewer, $id )->allowed ) {
			return View::editor_empty( self::NAME, $block, __( 'The coming-soon notice shows on a course page.', 'rooster-lms' ) );
		}
		$page = CoursePage::for( $id );
		if ( null === $page || ! $page->coming_soon() ) {
			return View::editor_empty( self::NAME, $block, __( 'This course is open: the coming-soon notice is hidden.', 'rooster-lms' ) );
		}
		$course = $page->course;
		$flags  = $course->coming_soon_flags;
		$launch = $course->available_from;
		$ms     = null !== $launch ? Clock::datetime_ms( $launch ) : null;
		$show   = $a['show'];
		$intro  = '';
		$action = '';
		$dated  = false;
		if ( in_array( $show, array( 'all', 'message' ), true ) ) {
			$message = trim( $page->text( CourseTextKind::COMING_SOON ) );
			$intro  .= '<div class="rooster-lms-coming-soon__message">' . ( '' !== $message ? wp_kses_post( $message ) : '<p>' . esc_html__( 'This course is coming soon.', 'rooster-lms' ) . '</p>' ) . '</div>';
			if ( null !== $launch ) {
				$when = esc_html( Format::date( $launch, (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ) );
				if ( null !== $ms ) {
					$when = '<time class="rooster-lms-coming-soon__time" datetime="' . esc_attr( gmdate( 'c', intdiv( $ms, 1000 ) ) ) . '">' . $when . '</time>';
				}
				/* translators: %s: date and time the course opens. */
				$intro .= '<p class="rooster-lms-coming-soon__date">' . sprintf( esc_html__( 'Opens on %s', 'rooster-lms' ), $when ) . '</p>';
				$dated  = true;
			}
		}
		$countdown = 'countdown' === $show || ( 'all' === $show && 0 !== ( $flags & ComingSoonFlag::COUNTDOWN->value ) );
		if ( $countdown && null !== $ms ) {
			$action .= self::countdown( $ms, ! $dated );
		}
		if ( 'all' === $show && 0 !== ( $flags & ComingSoonFlag::SHOW_PRICE->value ) ) {
			$price = apply_filters( 'rooster_lms_coming_soon_price', '', $id );
			if ( is_string( $price ) && '' !== $price ) {
				$intro .= '<div class="rooster-lms-coming-soon__price">' . wp_kses_post( $price ) . '</div>';
			}
		}
		if ( in_array( $show, array( 'all', 'waitlist' ), true ) ) {
			$action .= self::waitlist( $id, $viewer );
		}
		return View::section( self::NAME, $block, $a, __( 'Coming soon', 'rooster-lms' ), self::body( $intro, $action ), array( 'data-course' => $id ) );
	}

	private static function body( string $intro, string $action ): string {
		if ( '' === $intro && '' === $action ) {
			return '';
		}
		return '<div class="rooster-lms-coming-soon__body">'
			. ( '' !== $intro ? '<div class="rooster-lms-coming-soon__intro">' . $intro . '</div>' : '' )
			. ( '' !== $action ? '<div class="rooster-lms-coming-soon__action">' . $action . '</div>' : '' )
			. '</div>';
	}

	public static function countdown( int $until_ms, bool $with_date = true ): string {
		View::enqueue_script();
		$left  = self::remaining( $until_ms, Clock::milliseconds() );
		$units = array(
			'd' => __( 'Days', 'rooster-lms' ),
			'h' => __( 'Hours', 'rooster-lms' ),
			'm' => __( 'Minutes', 'rooster-lms' ),
			's' => __( 'Seconds', 'rooster-lms' ),
		);
		$cells = '';
		foreach ( $units as $key => $label ) {
			$cells .= '<li class="rooster-lms-countdown__unit"><span class="rooster-lms-countdown__value" data-unit="' . esc_attr( $key ) . '">' . esc_html( str_pad( (string) $left[ $key ], 2, '0', STR_PAD_LEFT ) ) . '</span><span class="rooster-lms-countdown__label">' . esc_html( $label ) . '</span></li>';
		}
		$line = '';
		if ( $with_date ) {
			$iso = gmdate( 'c', intdiv( $until_ms, 1000 ) );
			/* translators: %s: date and time. */
			$until = sprintf( __( 'Until %s', 'rooster-lms' ), Format::date( gmdate( 'Y-m-d H:i:s', intdiv( $until_ms, 1000 ) ), (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) ) );
			$line  = '<p class="rooster-lms-countdown__until"><time class="rooster-lms-countdown__time" datetime="' . esc_attr( $iso ) . '">' . esc_html( $until ) . '</time></p>';
		}
		return '<div class="rooster-lms-countdown" data-rl-countdown="" data-until="' . esc_attr( (string) $until_ms ) . '"' . ( $left['done'] ? ' data-done="true"' : '' ) . '>'
			. $line
			. '<ol class="rooster-lms-countdown__units" aria-hidden="true">' . $cells . '</ol>'
			. '<p class="rooster-lms-countdown__done"' . ( $left['done'] ? '' : ' hidden' ) . '>' . esc_html__( 'Now open.', 'rooster-lms' ) . '</p></div>';
	}

	public static function remaining( int $until_ms, int $now_ms ): array {
		$left = max( 0, intdiv( $until_ms - $now_ms, 1000 ) );
		return array(
			'd'    => intdiv( $left, 86400 ),
			'h'    => intdiv( $left % 86400, 3600 ),
			'm'    => intdiv( $left % 3600, 60 ),
			's'    => $left % 60,
			'done' => 0 === $left,
		);
	}

	public static function site_ms( string $local ): ?int {
		try {
			$date = new \DateTimeImmutable( str_replace( 'T', ' ', $local ), wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}
		return $date->getTimestamp() * 1000;
	}

	private static function waitlist( int $course_id, int $viewer ): string {
		View::enqueue_script();
		$attrs = ' data-rl-waitlist="' . esc_attr( (string) $course_id ) . '"';
		if ( $viewer > 0 ) {
			Interactivity::no_page_cache();
			$joined = Services::waitlist()->has( $viewer, $course_id );
			return '<div class="rooster-lms-waitlist"' . $attrs . '>'
				. '<button type="button" class="rooster-lms-button rooster-lms-button--primary rooster-lms-button--block wp-element-button rooster-lms-waitlist__toggle" aria-pressed="' . ( $joined ? 'true' : 'false' ) . '"'
				. ' data-join="' . esc_attr__( 'Notify me when it opens', 'rooster-lms' ) . '" data-leave="' . esc_attr__( 'Leave the waitlist', 'rooster-lms' ) . '">'
				. esc_html( $joined ? __( 'Leave the waitlist', 'rooster-lms' ) : __( 'Notify me when it opens', 'rooster-lms' ) ) . '</button>'
				. '<p class="rooster-lms-waitlist__status" role="status">' . ( $joined ? esc_html__( 'You are on the waitlist. We will e-mail you when the course opens.', 'rooster-lms' ) : '' ) . '</p></div>';
		}
		if ( ! CommunitySettings::get( 'waitlist_guests' ) ) {
			return '<div class="rooster-lms-waitlist"' . $attrs . '>' . Markup::login_prompt( __( 'Log in to join the waitlist.', 'rooster-lms' ) ) . '</div>';
		}
		$field = wp_unique_id( 'rooster-lms-waitlist-email-' );
		return '<div class="rooster-lms-waitlist"' . $attrs . '><form class="rooster-lms-waitlist__form" method="post" action="#" novalidate>'
			. '<label class="rooster-lms-waitlist__label" for="' . esc_attr( $field ) . '">' . esc_html__( 'Your e-mail address', 'rooster-lms' ) . '</label>'
			. '<div class="rooster-lms-input-group"><input class="rooster-lms-input" type="email" id="' . esc_attr( $field ) . '" name="email" required autocomplete="email" maxlength="190">'
			. '<button type="submit" class="rooster-lms-button rooster-lms-button--primary wp-element-button">' . esc_html__( 'Notify me when it opens', 'rooster-lms' ) . '</button></div>'
			. '</form><p class="rooster-lms-waitlist__status" role="status"></p></div>';
	}

	public static function shortcode( $atts = array() ): string {
		return \RoosterLMS\Display\DisplayModule::shortcode( self::NAME, self::SHORTCODE, self::SHORTCODE_ATTRS, $atts );
	}
}
