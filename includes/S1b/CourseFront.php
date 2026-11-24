<?php

namespace RoosterLMS\S1b;

use RoosterLMS\Blocks\Context;
use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Content\Course;
use RoosterLMS\Content\Delivery;
use RoosterLMS\Content\LinkKind;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Session;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class CourseFront {

	public const SESSIONS = 3;

	private static array $done = array();

	public static function after_enrol( $html, $block = array(), $instance = null ) {
		if ( ! is_string( $html ) || ! is_singular( PostTypes::COURSE ) ) {
			return $html;
		}
		$attrs     = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$course_id = Context::course_id( $attrs, $instance instanceof \WP_Block ? $instance : null );
		if ( $course_id <= 0 || isset( self::$done[ $course_id ] ) || Services::courses()->resolve_post( (int) get_queried_object_id() ) !== $course_id ) {
			return $html;
		}
		self::$done[ $course_id ] = true;
		$course                   = Services::course_repo()->get( $course_id );
		return null === $course ? $html : $html . self::panel( $course ) . self::links( $course );
	}

	public static function reset(): void {
		self::$done = array();
	}

	public static function panel( Course $course ): string {
		$sessions = array();
		foreach ( LiveData::for_course( $course->id ) as $list ) {
			foreach ( $list as $session ) {
				if ( $session instanceof Session && $session->is_scheduled() ) {
					$sessions[ $session->id ] = $session;
				}
			}
		}
		$upcoming = self::upcoming( array_values( $sessions ) );
		if ( Delivery::SELF_PACED === $course->delivery && $course->venue_id <= 0 && $course->capacity <= 0 && array() === $upcoming ) {
			return '';
		}
		$venue = null;
		if ( $course->venue_id > 0 ) {
			$venue = Services::venue_repo()->get( $course->venue_id );
		}
		$left   = $course->capacity > 0 ? Services::capacity()->remaining( $course->id ) : null;
		$badges = self::badges( $course->delivery, null === $venue ? '' : $venue->city, $left );
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SCHEDULE );
		$html   = '<section class="rooster-lms rooster-lms-course-schedule" aria-labelledby="rooster-lms-when-' . esc_attr( (string) $course->id ) . '" data-delivery="' . esc_attr( $course->delivery->slug() ) . '"' . \RoosterLMS\Blocks\Markup::ui_attr( 'course-schedule' ) . '>';
		$html  .= '<h2 class="rooster-lms-course-schedule__title" id="rooster-lms-when-' . esc_attr( (string) $course->id ) . '">' . esc_html__( 'When and where', 'rooster-lms' ) . '</h2>';
		if ( '' !== $badges ) {
			$html .= '<p class="rooster-lms-course-schedule__badges">' . $badges . '</p>';
		}
		if ( null !== $venue ) {
			$names = Services::venue_repo()->names( array( $venue->id ), Switcher::current() )[ $venue->id ] ?? array(
				'name'    => $venue->name,
				'address' => $venue->address,
			);
			$where = trim( implode( ', ', array_filter( array( (string) $names['name'], (string) $names['address'], $venue->city ) ) ) );
			$html .= '<p class="rooster-lms-course-schedule__venue" data-venue="' . esc_attr( (string) $venue->id ) . '"><span class="rooster-lms-course-schedule__label">' . esc_html__( 'Where:', 'rooster-lms' ) . '</span> ' . esc_html( $where );
			if ( '' !== $venue->map_url ) {
				$html .= ' · <a href="' . esc_url( $venue->map_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Map', 'rooster-lms' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span></a>';
			}
			$html .= '</p>';
		}
		if ( array() !== $sessions ) {
			$html .= self::sessions( $upcoming );
			if ( array() !== $upcoming ) {
				$html .= self::subscribe( $course );
			}
		}
		return $html . '</section>';
	}

	public static function delivery_words( Delivery $delivery, string $city ): string {
		return match ( $delivery ) {
			Delivery::ONLINE => __( 'Live online', 'rooster-lms' ),
			/* translators: %s: city. */
			Delivery::IN_PERSON => '' !== $city ? sprintf( __( 'In person · %s', 'rooster-lms' ), $city ) : __( 'In person', 'rooster-lms' ),
			/* translators: %s: city. */
			Delivery::HYBRID => '' !== $city ? sprintf( __( 'Hybrid · %s', 'rooster-lms' ), $city ) : __( 'Hybrid', 'rooster-lms' ),
			default => '',
		};
	}

	public static function badges( Delivery $delivery, string $city, ?int $left ): string {
		$words = self::delivery_words( $delivery, $city );
		$out   = '' !== $words ? Ui::badge( $words, Delivery::ONLINE === $delivery ? 'info sm' : 'primary sm' ) : '';
		if ( null !== $left ) {
			$out .= ( '' !== $out ? ' ' : '' ) . ( $left <= 0
				? Ui::badge( __( 'Full', 'rooster-lms' ), 'destructive sm' )
				/* translators: %s: number of places left. */
				: Ui::badge( sprintf( _n( '%s place left', '%s places left', $left, 'rooster-lms' ), Format::number( $left ) ), $left <= 5 ? 'warning sm' : 'secondary sm' ) );
		}
		return $out;
	}

	private static function upcoming( array $sessions ): array {
		if ( array() === $sessions ) {
			return array();
		}
		$next = LiveData::next_occurrences( $sessions );
		usort(
			$sessions,
			static function ( Session $a, Session $b ) use ( $next ): int {
				$x = isset( $next[ $a->id ] ) ? $next[ $a->id ]->starts_at : '9999';
				$y = isset( $next[ $b->id ] ) ? $next[ $b->id ]->starts_at : '9999';
				return array( $x, $a->id ) <=> array( $y, $b->id );
			}
		);
		return array_slice( array_values( array_filter( $sessions, static fn( Session $s ): bool => isset( $next[ $s->id ] ) ) ), 0, self::SESSIONS );
	}

	private static function sessions( array $sessions ): string {
		if ( array() === $sessions ) {
			return '<p class="rooster-lms-course-schedule__none">' . esc_html__( 'No upcoming dates yet.', 'rooster-lms' ) . '</p>';
		}
		$next   = LiveData::next_occurrences( $sessions );
		$now    = LiveData::now();
		$titles = LiveData::titles( $sessions );
		$urls   = LiveData::links( $sessions );
		$user   = get_current_user_id();
		$rows   = '';
		foreach ( $sessions as $s ) {
			$rows .= LiveMarkup::row( $s, $next[ $s->id ] ?? null, (string) ( $titles[ $s->id ] ?? '' ), (string) ( $urls[ $s->id ] ?? '' ), $user > 0 && LiveData::can_join( $s, $user ), $now, true );
		}
		return LiveMarkup::list( $rows, 'list', __( 'No upcoming dates yet.', 'rooster-lms' ) );
	}

	private static function subscribe( Course $course ): string {
		$feed = \RoosterLMS\Events\Feed::course_url( $course->id, $course->visibility, get_current_user_id() );
		if ( '' === $feed ) {
			return '';
		}
		\RoosterLMS\Blocks\Render\Events::enqueue();
		$name = wp_strip_all_tags( html_entity_decode( (string) get_the_title( (int) get_queried_object_id() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return '<div class="rooster-lms-course-schedule__subscribe">' . \RoosterLMS\Events\CalendarLinks::subscribe( $feed, '' !== $name ? $name : wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</div>';
	}

	public static function links( Course $course ): string {
		$next    = array();
		$related = array();
		foreach ( Services::course_links()->links( $course->id ) as $link ) {
			if ( LinkKind::CONTINUES === $link['kind'] ) {
				$next[] = (int) $link['linked_id'];
			} else {
				$related[] = (int) $link['linked_id'];
			}
		}
		$earlier = $course->edition_of > 0 ? Services::course_links()->earlier_editions( $course->id ) : array();
		$all     = array_values( array_unique( array_merge( $next, $earlier, $related ) ) );
		if ( array() === $all ) {
			return '';
		}
		$titles = Services::posts()->titles( ObjectType::COURSE, $all, Switcher::current() );
		$live = Services::course_repo()->get_many( $all );
		$link = static function ( int $id ) use ( $titles, $live ): string {
			$post = (int) ( $titles[ $id ]['post_id'] ?? 0 );
			if ( $post <= 0 || 'publish' !== get_post_status( $post ) || ! isset( $live[ $id ] ) || ! $live[ $id ]->is_active() ) {
				return '';
			}
			return '<a href="' . esc_url( Services::posts()->permalink( $post ) ) . '">' . esc_html( (string) $titles[ $id ]['title'] ) . '</a>';
		};
		$line   = static function ( string $label, array $ids, string $key ) use ( $link ): string {
			$items = array_filter( array_map( $link, $ids ) );
			if ( array() === $items ) {
				return '';
			}
			return '<p class="rooster-lms-course-links__' . esc_attr( $key ) . '"><span class="rooster-lms-course-links__label">' . esc_html( $label ) . '</span> ' . implode( ', ', $items ) . '</p>';
		};
		$body   = $line( __( 'Next:', 'rooster-lms' ), $next, 'next' )
			. $line( __( 'Earlier editions:', 'rooster-lms' ), $earlier, 'earlier' )
			. $line( __( 'Related:', 'rooster-lms' ), $related, 'related' );
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SCHEDULE );
		return '' === $body ? '' : '<nav class="rooster-lms rooster-lms-course-links" aria-label="' . esc_attr__( 'Related courses', 'rooster-lms' ) . '"' . \RoosterLMS\Blocks\Markup::ui_attr( 'course-links' ) . '>' . $body . '</nav>';
	}
}
