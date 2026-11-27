<?php

namespace RoosterLMS\Events;

use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Content\CourseVisibility;
use RoosterLMS\Content\Delivery;
use RoosterLMS\I18n\Format;
use RoosterLMS\Live\ProviderKey;

defined( 'ABSPATH' ) || exit;

final class Cards {

	private const FILTER = 'rooster-lms-events__filter';

	public static function card( Event $e, array $post, array $cta, array $a, int $user, ?array $facet = null, array $run = array(), array $teachers = array(), ?EventOffers $offers = null, string $group = '', bool $open = false ): string {
		$level   = max( 3, min( 6, (int) ( $a['headingLevel'] ?? 2 ) + 1 ) );
		$title   = (string) ( $post['title'] ?? '' );
		$url     = (string) ( $post['url'] ?? '' );
		$name    = '' !== $url ? '<a class="rooster-lms-events__title-link" href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		$image   = $post['image'] ?? null;
		$classes = 'rooster-lms-card rooster-lms-events__card' . ( empty( $a['showPrice'] ) ? ' is-no-price' : '' );
		$plain_card = 'plain' === ( $a['cardStyle'] ?? '' );
		if ( $plain_card && '' !== $url ) {
			$classes .= ' is-linked';
		}
		$filter = '';
		if ( null !== $facet ) {
			$filter = ' data-f-category="' . esc_attr( implode( ' ', array_map( 'intval', (array) $facet['category'] ) ) ) . '" data-f-trainer="' . esc_attr( implode( ' ', array_map( 'intval', (array) $facet['trainer'] ) ) ) . '"'
				. ' data-f-city="' . esc_attr( (string) $facet['city'] ) . '" data-f-month="' . esc_attr( (string) $facet['month'] ) . '"' . ( empty( $facet['hidden'] ) ? '' : ' hidden' );
		}
		$html = '<li class="rooster-lms-events__item" id="rl-ev-' . esc_attr( (string) $e->id() ) . '" data-occurrence="' . esc_attr( (string) $e->id() ) . '" data-delivery="' . esc_attr( $e->delivery()->slug() ) . '" data-cta="' . esc_attr( $cta['kind'] ) . '"' . $filter . '>';
		if ( 'accordion' === ( $a['cardStyle'] ?? '' ) ) {
			return $html . self::fold( $e, $post, $cta, $a, $user, $level, $offers, $group, $open ) . '</li>';
		}
		$html .= '<article class="' . esc_attr( $classes ) . '">';
		if ( $plain_card ) {
			$body = 'row' === ( $a['cardFrame'] ?? '' ) ? self::row_body( $e, $cta, $a, $level, $name, $run, $teachers, $offers ) : self::plain_body( $e, $cta, $a, $level, $name, $run );
			return $html . $body . '</article></li>';
		}
		if ( 'rows' === ( $a['cardStyle'] ?? '' ) ) {
			return $html . self::line_parts( $e, $post, $cta, $a, $user, $level, $name, $offers ) . '</article></li>';
		}
		$date = self::date_tile( $e );
		$plain = 'prospectus' === ( $a['design'] ?? '' ) && 'list' === ( $a['view'] ?? '' );
		$photo = ( $a['showImage'] ?? true ) && is_array( $image ) && '' !== (string) ( $image['src'] ?? '' );
		if ( ! $plain && $photo ) {
			$html .= '<figure class="rooster-lms-events__media"><img class="rooster-lms-events__image" src="' . esc_url( (string) $image['src'] ) . '" alt="' . esc_attr( (string) $image['alt'] ) . '"'
				. ( (int) $image['width'] > 0 ? ' width="' . esc_attr( (string) (int) $image['width'] ) . '" height="' . esc_attr( (string) (int) $image['height'] ) . '"' : '' )
				. ' loading="lazy" decoding="async" />' . $date . '</figure>';
			$date  = '';
		} elseif ( ! $plain && 'list' === ( $a['view'] ?? '' ) ) {
			$html .= $date;
			$date  = '';
		}
		$html  .= '<div class="rooster-lms-card__body">' . $date
			. ( ( $a['showKind'] ?? true ) ? '<p class="rooster-lms-events__kind">' . self::kind( $e ) . '</p>' : '' )
			. '<h' . $level . ' class="rooster-lms-events__title">' . $name . '</h' . $level . '>';
		$course = (string) ( $post['course_title'] ?? '' );
		if ( ( $a['showCourse'] ?? true ) && '' !== $course && $course !== $title ) {
			$html .= '<p class="rooster-lms-events__course">' . esc_html( $course ) . '</p>';
		}
		$labels = (bool) ( $a['showLabels'] ?? true );
		$term   = static fn( string $text ): string => '<dt class="rooster-lms-events__term' . ( $labels ? '' : ' screen-reader-text' ) . '">' . esc_html( $text ) . '</dt>';
		$html  .= '<dl class="rooster-lms-events__facts' . ( $labels ? '' : ' is-unlabelled' ) . '">' . $term( __( 'When', 'rooster-lms' ) )
			. '<dd class="rooster-lms-events__when">' . self::time( $e, $e->occurrence->start(), true )
			. '<span class="rooster-lms-events__sub"><span class="rooster-lms-events__duration">' . esc_html( LiveMarkup::duration( $e->session->duration_min ) ) . '</span>'
			. '<span class="rooster-lms-events__zone" data-rl-ev-zone hidden></span></span></dd>';
		if ( Delivery::ONLINE !== $e->delivery() && null !== $e->venue ) {
			$html .= $term( __( 'Where', 'rooster-lms' ) ) . '<dd class="rooster-lms-events__venue">' . esc_html( $e->venue_line() ) . '</dd>';
		}
		$cta_html = $cta['html'];
		if ( 'buy' === $cta['kind'] && 1 === preg_match( '#<p class="rooster-lms-buy__price">(.*?)</p>#s', $cta_html, $m ) ) {
			$cta_html = str_replace( $m[0], '', $cta_html );
			if ( ! empty( $a['showPrice'] ) ) {
				$html .= '<dt class="rooster-lms-events__term">' . esc_html__( 'Price', 'rooster-lms' ) . '</dt><dd class="rooster-lms-events__price">' . $m[1] . '</dd>';
			}
		}
		$html .= '</dl>';
		if ( $e->more_count > 0 && ( $a['showMoreDates'] ?? true ) ) {
			$html .= self::more( $e );
		}
		if ( ! empty( $a['showPlaces'] ) && ( null === $offers || null === $offers->apply( $e ) ) ) {
			$html .= self::seats( $e, (bool) ( $a['showBar'] ?? true ) );
		}
		$html .= Notify::notice( $e->id(), $e->course_id )
			. '<div class="rooster-lms-events__actions">' . $cta_html . ( ( $a['showCalendar'] ?? true ) ? ' ' . self::calendar_menu( $e, $post, $user ) . ' ' . self::subscribe_menu( $e, $post, $user ) : '' ) . '</div>'
			. '</div></article></li>';
		return $html;
	}

	private static function line_parts( Event $e, array $post, array $cta, array $a, int $user, int $level, string $name, ?EventOffers $offers ): string {
		$image  = $post['image'] ?? null;
		$photo  = ! empty( $a['showImage'] ) && is_array( $image ) && '' !== (string) ( $image['src'] ?? '' );
		$html   = '<div class="rooster-lms-events__lead">'
			. ( $photo ? '<img class="rooster-lms-events__image" src="' . esc_url( (string) $image['src'] ) . '" alt="' . esc_attr( (string) $image['alt'] ) . '"'
				. ( (int) $image['width'] > 0 ? ' width="' . esc_attr( (string) (int) $image['width'] ) . '" height="' . esc_attr( (string) (int) $image['height'] ) . '"' : '' )
				. ' loading="lazy" decoding="async" />' : '' )
			. self::date_tile( $e, true ) . '</div>';
		$html  .= '<div class="rooster-lms-events__text">'
			. ( ! empty( $a['showKind'] ) ? '<p class="rooster-lms-events__kind">' . self::kind( $e ) . '</p>' : '' )
			. '<h' . $level . ' class="rooster-lms-events__title">' . $name . '</h' . $level . '>';
		$course = (string) ( $post['course_title'] ?? '' );
		$title  = (string) ( $post['title'] ?? '' );
		if ( ! empty( $a['showCourse'] ) && '' !== $course && $course !== $title ) {
			$html .= '<p class="rooster-lms-events__course">' . esc_html( $course ) . '</p>';
		}
		$html .= '<p class="rooster-lms-events__meta">' . self::line_facts( $e ) . '</p>';
		if ( $e->more_count > 0 && ! empty( $a['showMoreDates'] ) ) {
			$html .= self::more( $e );
		}
		$deal = '';
		if ( ! empty( $a['showPrice'] ) && null !== $offers ) {
			$fee   = self::line_fee( $e, $offers );
			$deal .= '' !== $fee ? '<p class="rooster-lms-events__price">' . $fee . '</p>' : '';
		}
		if ( ! empty( $a['showPlaces'] ) && ( null === $offers || null === $offers->apply( $e ) ) ) {
			$deal .= ! empty( $a['showBar'] ) ? self::seats( $e ) : self::seats_line( $e );
		}
		return $html . '</div><div class="rooster-lms-events__deal">' . $deal . '</div>'
			. '<div class="rooster-lms-events__action">' . Notify::notice( $e->id(), $e->course_id ) . $cta['html']
			. ( ! empty( $a['showCalendar'] ) ? ' ' . self::calendar_menu( $e, $post, $user ) . ' ' . self::subscribe_menu( $e, $post, $user ) : '' ) . '</div>';
	}

	private static function fold( Event $e, array $post, array $cta, array $a, int $user, int $level, ?EventOffers $offers, string $group, bool $open ): string {
		$title = (string) ( $post['title'] ?? '' );
		$price = ! empty( $a['showPrice'] ) && null !== $offers ? self::line_fee( $e, $offers ) : '';
		$html  = '<details class="rooster-lms-events__fold"' . ( '' !== $group ? ' name="' . esc_attr( $group ) . '"' : '' ) . ( $open ? ' open' : '' ) . '>'
			. '<summary class="rooster-lms-events__summary">' . self::date_tile( $e, true, 'span' )
			. '<h' . $level . ' class="rooster-lms-events__title">' . esc_html( $title ) . '</h' . $level . '>'
			. '<span class="rooster-lms-events__meta">' . self::line_facts( $e ) . '</span>'
			. '<span class="rooster-lms-events__side">' . ( '' !== $price ? '<span class="rooster-lms-events__price">' . $price . '</span>' : '' )
			. '<span class="rooster-lms-events__chev" aria-hidden="true"></span></span></summary>'
			. '<div class="rooster-lms-events__panel">';
		$image = $post['image'] ?? null;
		if ( ! empty( $a['showImage'] ) && is_array( $image ) && '' !== (string) ( $image['src'] ?? '' ) ) {
			$html .= '<img class="rooster-lms-events__image" src="' . esc_url( (string) $image['src'] ) . '" alt="' . esc_attr( (string) $image['alt'] ) . '"'
				. ( (int) $image['width'] > 0 ? ' width="' . esc_attr( (string) (int) $image['width'] ) . '" height="' . esc_attr( (string) (int) $image['height'] ) . '"' : '' )
				. ' loading="lazy" decoding="async" />';
		}
		$html  .= ! empty( $a['showKind'] ) ? '<p class="rooster-lms-events__kind">' . self::kind( $e ) . '</p>' : '';
		$course = (string) ( $post['course_title'] ?? '' );
		if ( ! empty( $a['showCourse'] ) && '' !== $course && $course !== $title ) {
			$html .= '<p class="rooster-lms-events__course">' . esc_html( $course ) . '</p>';
		}
		$excerpt = trim( (string) ( $post['excerpt'] ?? '' ) );
		$html   .= '' !== $excerpt ? '<p class="rooster-lms-events__excerpt">' . esc_html( $excerpt ) . '</p>' : '';
		if ( $e->more_count > 0 && ! empty( $a['showMoreDates'] ) ) {
			$html .= self::more( $e );
		}
		$seats = '';
		if ( ! empty( $a['showPlaces'] ) && ( null === $offers || null === $offers->apply( $e ) ) ) {
			$seats = ! empty( $a['showBar'] ) ? self::seats( $e ) : self::seats_line( $e );
		}
		return $html . '<div class="rooster-lms-events__action">' . Notify::notice( $e->id(), $e->course_id ) . $cta['html']
			. ( ! empty( $a['showCalendar'] ) ? ' ' . self::calendar_menu( $e, $post, $user ) . ' ' . self::subscribe_menu( $e, $post, $user ) : '' )
			. $seats . '</div></div></details>';
	}

	private static function line_facts( Event $e ): string {
		$start = $e->occurrence->start();
		$end   = $e->occurrence->end();
		$zone  = $e->zone();
		$utc   = static fn( \DateTimeImmutable $d ): string => gmdate( 'Y-m-d\TH:i:s\Z', $d->getTimestamp() );
		$attrs = ' data-tz="' . esc_attr( $zone->getName() ) . '" data-rl-ev-time title="' . esc_attr( LiveMarkup::city( $zone->getName() ) ) . '"';
		$time  = (string) get_option( 'time_format', 'H:i' );
		return '<time class="rooster-lms-events__moment" datetime="' . esc_attr( $utc( $start ) ) . '" data-rl-ev-format="weekday"' . $attrs . '>' . esc_html( (string) wp_date( 'l', $start->getTimestamp(), $zone ) ) . '</time> · '
			. '<time class="rooster-lms-events__moment" datetime="' . esc_attr( $utc( $start ) ) . '" data-end="' . esc_attr( $utc( $end ) ) . '" data-rl-ev-format="range"' . $attrs . '>'
			/* translators: 1: a session's start time, 2: its end time (e.g. "18:00 to 19:00"). */
			. esc_html( sprintf( __( '%1$s to %2$s', 'rooster-lms' ), (string) wp_date( $time, $start->getTimestamp(), $zone ), (string) wp_date( $time, $end->getTimestamp(), $zone ) ) ) . '</time> · '
			. esc_html( self::short_place( $e ) );
	}

	public static function short_place( Event $e ): string {
		if ( Delivery::ONLINE === $e->delivery() ) {
			return __( 'Online, live', 'rooster-lms' );
		}
		$name  = null === $e->venue ? '' : trim( (string) $e->venue['name'] );
		$city  = null === $e->venue ? '' : trim( (string) $e->venue['city'] );
		$place = '' !== $name ? $name : ( '' !== $city ? $city : __( 'In person', 'rooster-lms' ) );
		/* translators: %s: the venue, e.g. "Studio 1, Athens". */
		return Delivery::HYBRID === $e->delivery() ? sprintf( __( 'Online and %s', 'rooster-lms' ), $place ) : $place;
	}

	private static function line_fee( Event $e, EventOffers $offers ): string {
		$price = $offers->price( $e );
		if ( null !== $price && 0.0 === (float) $price['price'] ) {
			return esc_html__( 'Free', 'rooster-lms' );
		}
		return self::fee( $e, $offers );
	}

	private static function seats_line( Event $e ): string {
		$left = $e->places_left;
		if ( null === $left ) {
			return '';
		}
		/* translators: %s: seats left. */
		$text = $left > 0 ? sprintf( _n( '%s seat left', '%s seats left', $left, 'rooster-lms' ), Format::number( $left ) ) : __( 'Full', 'rooster-lms' );
		return '<p class="rooster-lms-events__seats' . ( $left <= 0 ? ' is-full' : ( $left <= 5 ? ' is-low' : '' ) ) . '"' . ( $left <= 0 ? ' data-status="full"' : ( $left <= 5 ? ' data-status="few"' : '' ) ) . '>' . esc_html( $text ) . '</p>';
	}

	private static function plain_body( Event $e, array $cta, array $a, int $level, string $name, array $run = array() ): string {
		$price = '';
		if ( ! empty( $a['showPrice'] ) && 'buy' === $cta['kind'] && 1 === preg_match( '#<p class="rooster-lms-buy__price">(.*?)</p>#s', (string) $cta['html'], $m ) ) {
			$price = '<p class="rooster-lms-events__price">' . $m[1] . '</p>';
		}
		return '<p class="rooster-lms-events__when">' . ( count( $run ) > 1 ? self::days( $run ) : self::time( $e, $e->occurrence->start(), true ) ) . '</p>'
			. '<h' . $level . ' class="rooster-lms-events__title">' . $name . '</h' . $level . '>'
			. '<p class="rooster-lms-events__meta">' . self::kind( $e ) . ' · ' . esc_html( LiveMarkup::duration( $e->session->duration_min ) ) . '</p>'
			. $price;
	}

	private static function row_body( Event $e, array $cta, array $a, int $level, string $name, array $run, array $teachers, ?EventOffers $offers ): string {
		$line = self::line( $e, $a, $teachers, $offers );
		return '<p class="rooster-lms-events__when">' . ( count( $run ) > 1 ? self::days( $run ) : self::time( $e, $e->occurrence->start(), true ) ) . '</p>'
			. '<h' . $level . ' class="rooster-lms-events__title">' . $name . '</h' . $level . '>'
			. ( '' !== $line ? '<p class="rooster-lms-events__meta">' . $line . '</p>' : '' )
			. '<p class="rooster-lms-events__delivery">' . self::icon( Delivery::ONLINE === $e->delivery() ? 'monitor' : 'map-pin' ) . '<span class="rooster-lms-events__delivery-text">' . esc_html( self::place( $e ) ) . '</span></p>'
			. '<div class="rooster-lms-events__action">' . Notify::notice( $e->id(), $e->course_id ) . $cta['html'] . '</div>';
	}

	private static function line( Event $e, array $a, array $teachers, ?EventOffers $offers ): string {
		$names = array_values( array_filter( array_map( static fn( array $t ): string => trim( (string) $t['name'] ), $teachers ) ) );
		$out   = array() === $names ? '' : '<span class="rooster-lms-events__teachers">' . esc_html( wp_sprintf( '%l', $names ) ) . '.</span>';
		$price = ! empty( $a['showPrice'] ) && null !== $offers ? self::fee( $e, $offers ) : '';
		$left  = ! empty( $a['showPlaces'] ) && ( null === $offers || null === $offers->apply( $e ) ) ? $e->places_left : null;
		if ( '' === $price && null === $left ) {
			return $out;
		}
		$places = '';
		if ( null !== $left ) {
			$cap = null !== $e->capacity && $e->capacity > 0 ? $e->capacity : 0;
			if ( '' !== $price ) {
				if ( $left > 0 ) {
					/* translators: %s: number of places left, after the price in a sentence ("100,00 €, 34 places left."). */
					$text = sprintf( _nx( '%s place left', '%s places left', $left, 'after the price in a sentence', 'rooster-lms' ), Format::number( $left ) );
				} elseif ( $cap > 0 ) {
					/* translators: %s: the course's places, all taken, after the price in a sentence ("140,00 €, all 8 places taken."). */
					$text = sprintf( _nx( 'the %s place taken', 'all %s places taken', $cap, 'after the price in a sentence', 'rooster-lms' ), Format::number( $cap ) );
				} else {
					$text = _x( 'no places left', 'after the price in a sentence', 'rooster-lms' );
				}
			} else {
				/* translators: %s: number of places left. */
				$text = $left > 0 ? sprintf( _n( '%s place left', '%s places left', $left, 'rooster-lms' ), Format::number( $left ) ) : __( 'Full', 'rooster-lms' );
			}
			$places = '<span class="rooster-lms-events__places' . ( $left <= 0 ? ' is-full' : ( $left <= 5 ? ' is-low' : '' ) ) . '"' . ( $left <= 0 ? ' data-status="full"' : ( $left <= 5 ? ' data-status="few"' : '' ) ) . '>' . esc_html( $text ) . '</span>';
		}
		$terms = '' !== $price && '' !== $places ? $price . ', ' . $places : $price . $places;
		return ( '' !== $out ? $out . ' ' : '' ) . '<span class="rooster-lms-events__terms">' . $terms . '.</span>';
	}

	public static function place( Event $e ): string {
		if ( Delivery::ONLINE === $e->delivery() ) {
			return __( 'Online, live', 'rooster-lms' );
		}
		$city = null === $e->venue ? '' : trim( (string) $e->venue['city'] );
		$name = null === $e->venue ? '' : trim( (string) $e->venue['name'] );
		if ( Delivery::HYBRID === $e->delivery() ) {
			/* translators: %s: the venue, e.g. "Studio 1, Athens". */
			return '' !== $city ? sprintf( __( 'Online and %s', 'rooster-lms' ), $city ) : __( 'Hybrid', 'rooster-lms' );
		}
		return '' !== $city ? $city : ( '' !== $name ? $name : __( 'In person', 'rooster-lms' ) );
	}

	private static function icon( string $slug ): string {
		if ( ! function_exists( 'rooster_icon' ) || ! \RoosterLMS\UI\Theme::declares( 'C11' ) ) {
			return '';
		}
		$icon = (string) rooster_icon(
			$slug,
			array(
				'width'  => 24,
				'height' => 24,
			)
		);
		return '' === $icon ? '' : '<span class="rooster-lms-events__icon" aria-hidden="true">' . $icon . '</span>';
	}

	public static function day_runs( array $events ): array {
		$open = array();
		$runs = array();
		foreach ( $events as $e ) {
			$day = $e->occurrence->start()->setTimezone( $e->zone() )->format( 'Y-m-d' );
			$was = $open[ $e->course_id ] ?? null;
			if ( null !== $was && ( $day === $was[1] || ( new \DateTimeImmutable( $was[1] ) )->modify( '+1 day' )->format( 'Y-m-d' ) === $day ) ) {
				$runs[ $was[0] ][]        = $e;
				$runs[ $e->id() ]         = array();
				$open[ $e->course_id ][1] = $day;
				continue;
			}
			$runs[ $e->id() ]      = array( $e );
			$open[ $e->course_id ] = array( $e->id(), $day );
		}
		$out = array();
		foreach ( $runs as $id => $run ) {
			if ( 1 !== count( $run ) ) {
				$out[ $id ] = $run;
			}
		}
		return $out;
	}

	private static function days( array $run ): string {
		$stamps = array();
		foreach ( $run as $e ) {
			$key = $e->occurrence->start()->setTimezone( $e->zone() )->format( 'Y-m-d' );
			if ( ! isset( $stamps[ $key ] ) ) {
				$stamps[ $key ] = array( $e->occurrence->start()->getTimestamp(), $e->zone() );
			}
		}
		$keys  = array_keys( $stamps );
		$year  = (string) wp_date( 'Y', \RoosterLMS\Core\Clock::timestamp(), $run[0]->zone() );
		$items = array();
		foreach ( $keys as $i => $key ) {
			list( $ts, $zone ) = $stamps[ $key ];
			$next              = $keys[ $i + 1 ] ?? '';
			$last              = '' === $next;
			if ( ! $last && substr( $next, 0, 7 ) === substr( $key, 0, 7 ) ) {
				/* translators: PHP date format of a day in a run of days, before a later day of the same month, e.g. "Sat 5" (of "Sat 5 and Sun 6 Dec"). */
				$format = __( 'D j', 'rooster-lms' );
			} elseif ( $last && substr( $key, 0, 4 ) !== $year ) {
				/* translators: PHP date format of a live session's day, e.g. "Tue 14 Oct". */
				$format = __( 'D j M Y', 'rooster-lms' );
			} else {
				/* translators: PHP date format of a live session's day, e.g. "Tue 14 Oct". */
				$format = __( 'D j M', 'rooster-lms' );
			}
			$items[] = '<time class="rooster-lms-events__moment" datetime="' . esc_attr( $key ) . '">' . esc_html( (string) wp_date( $format, $ts, $zone ) ) . '</time>';
		}
		return wp_sprintf( '%l', $items );
	}

	public static function table_open( string $heading ): string {
		$heads = array(
			'day'   => __( 'Day', 'rooster-lms' ),
			'what'  => __( 'Session', 'rooster-lms' ),
			'time'  => __( 'Time', 'rooster-lms' ),
			'room'  => __( 'Room', 'rooster-lms' ),
			'who'   => __( 'Teacher', 'rooster-lms' ),
			'seats' => __( 'Seats', 'rooster-lms' ),
			'fee'   => __( 'Fee', 'rooster-lms' ),
		);
		$html  = '<table class="rooster-lms-events__table"' . ( '' !== $heading ? ' aria-labelledby="' . esc_attr( $heading ) . '"' : '' ) . '><thead><tr>';
		foreach ( $heads as $key => $text ) {
			$html .= '<th scope="col" class="rooster-lms-events__col rooster-lms-events__col--' . esc_attr( $key ) . '">' . esc_html( $text ) . '</th>';
		}
		return $html . '<th scope="col" class="rooster-lms-events__col rooster-lms-events__col--act"><span class="screen-reader-text">' . esc_html__( 'Action', 'rooster-lms' ) . '</span></th></tr></thead><tbody>';
	}

	public static function row( Event $e, array $post, array $cta, array $a, EventOffers $offers, array $teachers, ?array $facet = null ): string {
		$title  = (string) ( $post['title'] ?? '' );
		$url    = (string) ( $post['url'] ?? '' );
		$course = (string) ( $post['course_title'] ?? '' );
		$start  = $e->occurrence->start();
		$ts     = $start->getTimestamp();
		$zone   = $e->zone();
		$attrs  = ' data-tz="' . esc_attr( $zone->getName() ) . '" data-rl-ev-time title="' . esc_attr( LiveMarkup::city( $zone->getName() ) ) . '"';
		$utc    = static fn( \DateTimeImmutable $d ): string => gmdate( 'Y-m-d\TH:i:s\Z', $d->getTimestamp() );
		$time   = (string) get_option( 'time_format', 'H:i' );
		$filter = '';
		if ( null !== $facet ) {
			$filter = ' data-f-category="' . esc_attr( implode( ' ', array_map( 'intval', (array) $facet['category'] ) ) ) . '" data-f-trainer="' . esc_attr( implode( ' ', array_map( 'intval', (array) $facet['trainer'] ) ) ) . '"'
				. ' data-f-city="' . esc_attr( (string) $facet['city'] ) . '" data-f-month="' . esc_attr( (string) $facet['month'] ) . '"' . ( empty( $facet['hidden'] ) ? '' : ' hidden' );
		}
		$html = '<tr class="rooster-lms-events__item rooster-lms-events__row" id="rl-ev-' . esc_attr( (string) $e->id() ) . '" data-occurrence="' . esc_attr( (string) $e->id() ) . '" data-delivery="' . esc_attr( $e->delivery()->slug() ) . '" data-cta="' . esc_attr( $cta['kind'] ) . '"' . $filter . '>'
			. '<td class="rooster-lms-events__day"><time class="rooster-lms-events__moment" datetime="' . esc_attr( $utc( $start ) ) . '" data-rl-ev-format="day"' . $attrs . '>' . esc_html( (string) wp_date( __( 'D j M', 'rooster-lms' ), $ts, $zone ) ) . '</time></td>'
			. '<th scope="row" class="rooster-lms-events__what">' . ( '' !== $url ? '<a class="rooster-lms-events__title-link" href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) )
			. ( '' !== $course && $course !== $title ? '<small class="rooster-lms-events__note">' . esc_html( $course ) . '</small>' : '' ) . '</th>'
			. '<td class="rooster-lms-events__time"><time class="rooster-lms-events__moment" datetime="' . esc_attr( $utc( $start ) ) . '" data-end="' . esc_attr( $utc( $e->occurrence->end() ) ) . '" data-rl-ev-format="range"' . $attrs . '>'
			/* translators: 1: a session's start time, 2: its end time (e.g. "18:00 to 19:00"). */
			. esc_html( sprintf( __( '%1$s to %2$s', 'rooster-lms' ), (string) wp_date( $time, $ts, $zone ), (string) wp_date( $time, $e->occurrence->end()->getTimestamp(), $zone ) ) ) . '</time></td>'
			. '<td class="rooster-lms-events__room">' . esc_html( self::room( $e ) ) . '</td>'
			. '<td class="rooster-lms-events__who">' . esc_html( implode( ', ', array_column( $teachers, 'name' ) ) ) . '</td>'
			. self::seats_cell( $e, ! empty( $a['showPlaces'] ) && null === $offers->apply( $e ) )
			. '<td class="rooster-lms-events__fee">' . ( ! empty( $a['showPrice'] ) ? self::fee( $e, $offers ) : '' ) . '</td>'
			. '<td class="rooster-lms-events__act">' . Notify::notice( $e->id(), $e->course_id ) . $cta['html'] . '</td>'
			. '</tr>';
		return $html;
	}

	public static function room( Event $e ): string {
		$venue = '';
		if ( null !== $e->venue ) {
			$name  = trim( (string) $e->venue['name'] );
			$city  = trim( (string) $e->venue['city'] );
			$venue = '' === $name ? $city : ( '' !== $city && false === stripos( $name, $city ) ? $name . ', ' . $city : $name );
		}
		if ( Delivery::ONLINE === $e->delivery() || '' === $venue ) {
			return __( 'Online', 'rooster-lms' );
		}
		/* translators: %s: the venue, e.g. "Studio 1, Athens". */
		return Delivery::HYBRID === $e->delivery() ? sprintf( __( 'Online and %s', 'rooster-lms' ), $venue ) : $venue;
	}

	private static function seats_cell( Event $e, bool $show ): string {
		$left = $show ? $e->places_left : null;
		if ( null === $left ) {
			return '<td class="rooster-lms-events__seats"></td>';
		}
		if ( $left <= 0 ) {
			$cap = null !== $e->capacity && $e->capacity > 0 ? $e->capacity : 0;
			/* translators: 1: the places taken, 2: the course's places (e.g. "Full, 16 of 16"). */
			$text = $cap > 0 ? sprintf( __( 'Full, %1$s of %2$s', 'rooster-lms' ), Format::number( $cap ), Format::number( $cap ) ) : __( 'Full', 'rooster-lms' );
			return '<td class="rooster-lms-events__seats is-full" data-status="full">' . esc_html( $text ) . '</td>';
		}
		/* translators: %s: seats left. */
		$text = sprintf( _n( '%s seat left', '%s seats left', $left, 'rooster-lms' ), Format::number( $left ) );
		return '<td class="rooster-lms-events__seats' . ( $left <= 5 ? ' is-low' : '' ) . '"' . ( $left <= 5 ? ' data-status="few"' : '' ) . '>' . esc_html( $text ) . '</td>';
	}

	private static function fee( Event $e, EventOffers $offers ): string {
		if ( null !== $offers->apply( $e ) ) {
			return '';
		}
		$price = $offers->price_html( $e );
		if ( '' !== $price ) {
			return $price;
		}
		return \RoosterLMS\Content\EnrolPolicy::OPEN === $e->enrol_policy ? esc_html__( 'Free', 'rooster-lms' ) : '';
	}

	public static function kind( Event $e ): string {
		$city = null === $e->venue ? '' : (string) $e->venue['city'];
		if ( Delivery::IN_PERSON === $e->delivery() || Delivery::HYBRID === $e->delivery() ) {
			$hybrid = Delivery::HYBRID === $e->delivery();
			if ( '' === $city ) {
				return esc_html( $hybrid ? __( 'Hybrid', 'rooster-lms' ) : __( 'In person', 'rooster-lms' ) );
			}
			/* translators: %s: city. */
			return esc_html( sprintf( $hybrid ? __( 'Hybrid · %s', 'rooster-lms' ) : __( 'In person · %s', 'rooster-lms' ), $city ) );
		}
		$provider = in_array( $e->session->provider, array( ProviderKey::ZOOM, ProviderKey::EROOM, ProviderKey::TEAMS, ProviderKey::MEET, ProviderKey::STREAM ), true ) ? ' · ' . self::provider( $e->session->provider ) : '';
		return '<span class="rooster-lms-events__live">' . esc_html( __( 'Live online', 'rooster-lms' ) . $provider ) . '</span>';
	}

	public static function date_tile( Event $e, bool $heard = false, string $tag = 'p' ): string {
		$start = $e->occurrence->start()->getTimestamp();
		$tag   = 'span' === $tag ? 'span' : 'p';
		return '<' . $tag . ' class="rooster-lms-events__date"' . ( $heard ? '' : ' aria-hidden="true"' ) . '><b class="rooster-lms-events__date-day">' . esc_html( Format::number( (int) wp_date( 'j', $start, $e->zone() ) ) ) . '</b>'
			. ( $heard ? ' ' : '' ) . '<span class="rooster-lms-events__date-month">' . esc_html( (string) wp_date( 'M', $start, $e->zone() ) ) . '</span></' . $tag . '>';
	}

	public static function seats( Event $e, bool $bar = true ): string {
		$left = $e->places_left;
		if ( null === $left ) {
			return '';
		}
		$cap   = null !== $e->capacity && $e->capacity >= $left ? $e->capacity : null;
		$class = 'rooster-lms-events__seats' . ( $left <= 0 ? ' is-full' : ( $left <= 5 ? ' is-low' : '' ) );
		if ( $left <= 0 ) {
			$text = __( 'Full', 'rooster-lms' );
		} elseif ( null !== $cap ) {
			/* translators: 1: places left, 2: the course's places. */
			$text = sprintf( _n( '%1$s of %2$s place left', '%1$s of %2$s places left', $left, 'rooster-lms' ), Format::number( $left ), Format::number( $cap ) );
		} else {
			/* translators: %s: number of places left. */
			$text = sprintf( _n( '%s place left', '%s places left', $left, 'rooster-lms' ), Format::number( $left ) );
		}
		$line = $bar && null !== $cap && $cap > 0 ? '<progress class="rooster-lms-events__bar" max="' . esc_attr( (string) $cap ) . '" value="' . esc_attr( (string) ( $cap - max( 0, $left ) ) ) . '" aria-hidden="true"></progress>' : '';
		return '<p class="' . esc_attr( $class ) . '"' . ( $left <= 0 ? ' data-status="full"' : ( $left <= 5 ? ' data-status="few"' : '' ) ) . '><span class="rooster-lms-events__seats-text">' . esc_html( $text ) . '</span>' . $line . '</p>';
	}

	public static function provider( ProviderKey $key ): string {
		return match ( $key ) {
			ProviderKey::ZOOM, ProviderKey::EROOM => __( 'Zoom', 'rooster-lms' ),
			ProviderKey::TEAMS => __( 'Microsoft Teams', 'rooster-lms' ),
			ProviderKey::MEET => __( 'Google Meet', 'rooster-lms' ),
			ProviderKey::STREAM => __( 'Live stream', 'rooster-lms' ),
			ProviderKey::IN_PERSON => __( 'In person', 'rooster-lms' ),
			default => __( 'Online link', 'rooster-lms' ),
		};
	}

	public static function time( Event $e, \DateTimeImmutable $start, bool $end = false ): string {
		return '<time class="rooster-lms-events__moment" datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $start->getTimestamp() ) ) . '" data-rl-ev-time data-tz="' . esc_attr( $e->zone()->getName() ) . '"'
			. ( $end ? ' data-end="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->end()->getTimestamp() ) ) . '"' : '' ) . '>'
			. esc_html( LiveMarkup::when( $e->session, $start ) ) . '</time>';
	}

	private static function more( Event $e ): string {
		$items = '';
		foreach ( $e->more as $start ) {
			$items .= '<li class="rooster-lms-events__more-item">' . self::time( $e, new \DateTimeImmutable( $start, new \DateTimeZone( 'UTC' ) ) ) . '</li>';
		}
		$rest = $e->more_count - count( $e->more );
		if ( $rest > 0 ) {
			/* translators: %s: number of further dates. */
			$items .= '<li class="rooster-lms-events__more-item">' . esc_html( sprintf( _n( 'and %s more date', 'and %s more dates', $rest, 'rooster-lms' ), Format::number( $rest ) ) ) . '</li>';
		}
		/* translators: %s: number of further dates. */
		return '<details class="rooster-lms-events__more"><summary class="rooster-lms-events__more-summary">' . esc_html( sprintf( _n( '%s more date', '%s more dates', $e->more_count, 'rooster-lms' ), Format::number( $e->more_count ) ) ) . '</summary><ul class="rooster-lms-events__more-list">' . $items . '</ul></details>';
	}

	public static function calendar_menu( Event $e, array $post, int $user ): string {
		return CalendarLinks::menu(
			array(
				'title'    => (string) ( $post['title'] ?? '' ),
				'start'    => $e->occurrence->start(),
				'end'      => $e->occurrence->end(),
				'page'     => (string) ( $post['url'] ?? '' ),
				'location' => $e->location(),
				'zone'     => $e->zone()->getName(),
				'ics'      => self::ics_url( $e, $user ),
			),
			'sm',
			false,
			'link'
		);
	}

	public static function subscribe_menu( Event $e, array $post, int $user ): string {
		$feed = Feed::course_url( $e->course_id, $e->visibility, $user );
		$name = (string) ( $post['course_title'] ?? '' );
		return '' === $feed ? '' : CalendarLinks::subscribe( $feed, '' !== $name ? $name : (string) ( $post['title'] ?? '' ), 'sm', 'link' );
	}

	public static function ics_url( Event $e, int $user ): string {
		if ( CourseVisibility::PUBLIC === $e->visibility ) {
			return Feed::url( array( 'occurrence' => $e->id() ) );
		}
		return $user > 0 ? Feed::url(
			array(
				'course'     => $e->course_id,
				'occurrence' => $e->id(),
				'u'          => $user,
				't'          => FeedTokens::sign( $user, $e->course_id ),
			)
		) : '';
	}

	public static function calendar( array $events, array $posts, string $month, array $nav ): string {
		$site  = wp_timezone();
		$first = \DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01', $site );
		if ( false === $first ) {
			return '';
		}
		$by_day = array();
		foreach ( $events as $e ) {
			$day              = $e->occurrence->start()->setTimezone( $site )->format( 'Y-m-d' );
			$by_day[ $day ][] = $e;
		}
		$start_of_week = (int) get_option( 'start_of_week', 1 );
		$days          = (int) $first->format( 't' );
		$lead          = ( (int) $first->format( 'w' ) - $start_of_week + 7 ) % 7;
		$today         = wp_date( 'Y-m-d', \RoosterLMS\Core\Clock::timestamp(), $site );
		global $wp_locale;
		$head = '';
		for ( $i = 0; $i < 7; $i++ ) {
			$index = ( $start_of_week + $i ) % 7;
			$full  = $wp_locale instanceof \WP_Locale ? (string) $wp_locale->get_weekday( $index ) : (string) $index;
			$short = $wp_locale instanceof \WP_Locale ? (string) $wp_locale->get_weekday_abbrev( $full ) : $full;
			$head .= '<th scope="col" class="rooster-lms-events__weekday"><abbr class="rooster-lms-events__weekday-name" title="' . esc_attr( $full ) . '">' . esc_html( $short ) . '</abbr></th>';
		}
		$cells = array_fill( 0, $lead, '<td class="is-empty" aria-hidden="true"></td>' );
		for ( $d = 1; $d <= $days; $d++ ) {
			$date  = $first->format( 'Y-m-' ) . sprintf( '%02d', $d );
			$list  = $by_day[ $date ] ?? array();
			$label = (string) wp_date( (string) get_option( 'date_format', 'j F Y' ), $first->modify( '+' . ( $d - 1 ) . ' days' )->getTimestamp(), $site );
			$items = '';
			foreach ( $list as $e ) {
				$post   = $posts[ $e->id() ] ?? array();
				$url    = (string) ( $post['url'] ?? '' );
				$time   = '<time class="rooster-lms-events__moment" datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->start()->getTimestamp() ) ) . '" data-rl-ev-time data-rl-ev-short data-tz="' . esc_attr( $e->zone()->getName() ) . '">'
					. esc_html( (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $e->occurrence->start()->getTimestamp(), $e->zone() ) . ' (' . LiveMarkup::city( $e->zone()->getName() ) . ')' ) . '</time>';
				$text   = $time . ' <span class="rooster-lms-events__cal-title">' . esc_html( (string) ( $post['title'] ?? '' ) ) . '</span>';
				$items .= '<li class="rooster-lms-events__cal-item">' . ( '' !== $url ? '<a class="rooster-lms-events__cal-link" href="' . esc_url( $url ) . '">' . $text . '</a>' : $text ) . '</li>';
			}
			$class   = trim( ( array() === $list ? 'is-quiet' : 'has-events' ) . ( $date === $today ? ' is-today' : '' ) );
			$cells[] = '<td class="' . esc_attr( $class ) . '" data-date="' . esc_attr( $date ) . '"' . ( $date === $today ? ' aria-current="date"' : '' ) . '>'
				. '<span class="rooster-lms-events__day"><span class="rooster-lms-events__daynum" aria-hidden="true">' . esc_html( Format::number( $d ) ) . '</span><span class="screen-reader-text rooster-lms-events__daylong">' . esc_html( $label ) . '</span></span>'
				. ( '' !== $items ? '<ul class="rooster-lms-events__cal-list">' . $items . '</ul>' : '' ) . '</td>';
		}
		$fill = ( 7 - count( $cells ) % 7 ) % 7;
		for ( $i = 0; $i < $fill; $i++ ) {
			$cells[] = '<td class="is-empty" aria-hidden="true"></td>';
		}
		$rows = '';
		foreach ( array_chunk( $cells, 7 ) as $week ) {
			$rows .= '<tr>' . implode( '', $week ) . '</tr>';
		}
		$caption = (string) wp_date( 'F Y', $first->getTimestamp(), $site );
		$links   = '';
		if ( '' !== $nav[0] ) {
			$links .= '<a class="rooster-lms-events__month-prev" rel="nofollow" href="' . esc_url( Request::url( array( EventQuery::ARG_MONTH => $nav[0] ), array( EventQuery::ARG_PAGE ) ) ) . '">' . esc_html__( 'Previous month', 'rooster-lms' ) . '</a>';
		}
		if ( '' !== $nav[1] ) {
			$links .= '<a class="rooster-lms-events__month-next" rel="nofollow" href="' . esc_url( Request::url( array( EventQuery::ARG_MONTH => $nav[1] ), array( EventQuery::ARG_PAGE ) ) ) . '">' . esc_html__( 'Next month', 'rooster-lms' ) . '</a>';
		}
		$none = array() === $events ? '<p class="rooster-lms-events__none">' . esc_html__( 'No live lessons this month.', 'rooster-lms' ) . '</p>' : '';
		return '<div class="rooster-lms-events__calendar" data-rl-ev-calendar>'
			. ( '' !== $links ? '<nav class="rooster-lms-events__month-nav" aria-label="' . esc_attr__( 'Months', 'rooster-lms' ) . '">' . $links . '</nav>' : '' )
			. '<table class="rooster-lms-events__month"><caption class="rooster-lms-events__month-caption">' . esc_html( $caption ) . '</caption><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table>' . $none . '</div>';
	}

	public static function filters( EventQuery $q, array $a, array $facets, \DateTimeImmutable $now, bool $local = false ): string {
		$fields = '';
		$f      = static fn( string $key ): string => ' class="' . esc_attr( self::FILTER . '-select' ) . '" data-rl-ev-f="' . esc_attr( $key ) . '"';
		$set    = false;
		if ( array() !== $facets['categories'] ) {
			$fields .= Markup::select( EventQuery::ARG_CATEGORY, __( 'Category', 'rooster-lms' ), array( '' => __( 'All categories', 'rooster-lms' ) ) + $facets['categories'], $q->filter_term > 0 ? (string) $q->filter_term : '', $f( 'category' ), self::FILTER );
			$set     = $set || $q->filter_term > 0;
		}
		if ( '' === (string) ( $a['delivery'] ?? '' ) && count( $facets['deliveries'] ) > 1 ) {
			$options = array( '' => __( 'Any way', 'rooster-lms' ) );
			foreach ( $facets['deliveries'] as $slug ) {
				$options[ $slug ] = self::delivery_label( (string) $slug );
			}
			$fields .= Markup::select( EventQuery::ARG_DELIVERY, __( 'How', 'rooster-lms' ), $options, $q->delivery, $f( 'delivery' ), self::FILTER );
			$set     = $set || '' !== $q->delivery;
		}
		if ( '' === (string) ( $a['city'] ?? '' ) && array() !== $facets['cities'] ) {
			$fields .= Markup::select( EventQuery::ARG_CITY, __( 'City', 'rooster-lms' ), array( '' => __( 'Any city', 'rooster-lms' ) ) + array_combine( $facets['cities'], $facets['cities'] ), $q->city, $f( 'city' ), self::FILTER );
			$set     = $set || '' !== $q->city;
		}
		if ( 'calendar' !== ( $a['view'] ?? '' ) ) {
			$months = array( '' => __( 'Any month', 'rooster-lms' ) );
			$site   = $now->setTimezone( wp_timezone() );
			$first  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $site->format( 'Y-m-01' ), wp_timezone() );
			for ( $i = 0; $first instanceof \DateTimeImmutable && $i < (int) ( $a['months'] ?? 3 ); $i++ ) {
				$m                             = $first->modify( '+' . $i . ' months' );
				$months[ $m->format( 'Y-m' ) ] = (string) wp_date( 'F Y', $m->getTimestamp(), wp_timezone() );
			}
			$fields .= Markup::select( EventQuery::ARG_MONTH, __( 'Month', 'rooster-lms' ), $months, $q->month, $f( 'month' ), self::FILTER );
			$set     = $set || '' !== $q->month;
		}
		if ( 0 === (int) ( $a['trainer'] ?? 0 ) && array() !== $facets['trainers'] ) {
			$fields .= Markup::select( EventQuery::ARG_TRAINER, __( 'Trainer', 'rooster-lms' ), array( '' => __( 'Any trainer', 'rooster-lms' ) ) + $facets['trainers'], $q->trainer > 0 ? (string) $q->trainer : '', $f( 'trainer' ), self::FILTER );
			$set     = $set || $q->trainer > 0;
		}
		if ( '' === $fields ) {
			return '';
		}
		$skip    = array( EventQuery::ARG_CATEGORY, EventQuery::ARG_DELIVERY, EventQuery::ARG_CITY, EventQuery::ARG_TRAINER, EventQuery::ARG_PAGE, Notify::ARG_OUTCOME, Notify::FIELD_OCCURRENCE );
		$skip    = 'calendar' === ( $a['view'] ?? '' ) ? $skip : array_merge( $skip, array( EventQuery::ARG_MONTH ) );
		$clear   = Request::url( array(), array_merge( $skip, array( EventQuery::ARG_MONTH ) ) );
		$instant = ! empty( $a['applyOnChange'] );
		$show    = '<button type="submit" class="rooster-lms-button rooster-lms-button--secondary" data-rl-ev-show>' . esc_html__( 'Show', 'rooster-lms' ) . '</button>';
		$reset = $set || $local ? '<a class="rooster-lms-button rooster-lms-button--secondary rooster-lms-events__clear" href="' . esc_url( $clear ) . '" data-rl-ev-clear' . ( $set ? '' : ' hidden' ) . '>' . esc_html__( 'Clear filters', 'rooster-lms' ) . '</a>' : '';
		return '<form method="get" action="' . esc_url( Request::base() ) . '" class="rooster-lms-events__filters" role="search" aria-label="' . esc_attr__( 'Filter the events', 'rooster-lms' ) . '" data-rl-ev-filters'
			. ( $local ? ' data-rl-ev-local' : '' ) . ( $instant ? ' data-rl-ev-instant' : '' ) . '>'
			. Markup::hidden_args( $skip ) . $fields
			. '<div class="rooster-lms-events__filter-actions">' . ( $instant ? '<noscript>' . $show . '</noscript>' : $show ) . $reset . '</div></form>';
	}

	public static function pager( int $page, bool $next ): string {
		if ( $page <= 1 && ! $next ) {
			return '';
		}
		$links = '';
		if ( $page > 1 ) {
			$url    = 2 === $page ? Request::url( array(), array( EventQuery::ARG_PAGE, Notify::ARG_OUTCOME, Notify::FIELD_OCCURRENCE ) ) : Request::url( array( EventQuery::ARG_PAGE => $page - 1 ), array( Notify::ARG_OUTCOME, Notify::FIELD_OCCURRENCE ) );
			$links .= '<li class="rooster-lms-pager__item"><a class="rooster-lms-pager__link" rel="prev" href="' . esc_url( $url ) . '">' . esc_html__( 'Earlier dates', 'rooster-lms' ) . '</a></li>';
		}
		/* translators: %s: page number. */
		$links .= '<li class="rooster-lms-pager__item"><span class="rooster-lms-pager__current" aria-current="page">' . esc_html( sprintf( __( 'Page %s', 'rooster-lms' ), Format::number( $page ) ) ) . '</span></li>';
		if ( $next ) {
			$links .= '<li class="rooster-lms-pager__item"><a class="rooster-lms-pager__link" rel="next" href="' . esc_url( Request::url( array( EventQuery::ARG_PAGE => $page + 1 ), array( Notify::ARG_OUTCOME, Notify::FIELD_OCCURRENCE ) ) ) . '">' . esc_html__( 'Later dates', 'rooster-lms' ) . '</a></li>';
		}
		return '<nav class="rooster-lms-pager rooster-lms-events__pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul class="rooster-lms-pager__list">' . $links . '</ul></nav>';
	}

	public static function delivery_label( string $slug ): string {
		return match ( $slug ) {
			'in_person' => __( 'In person', 'rooster-lms' ),
			'hybrid' => __( 'Hybrid', 'rooster-lms' ),
			default => __( 'Online', 'rooster-lms' ),
		};
	}
}
