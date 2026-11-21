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

	public static function card( Event $e, array $post, array $cta, array $a, int $user, ?array $facet = null ): string {
		$level   = max( 3, min( 6, (int) ( $a['headingLevel'] ?? 2 ) + 1 ) );
		$title   = (string) ( $post['title'] ?? '' );
		$url     = (string) ( $post['url'] ?? '' );
		$name    = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		$image   = $post['image'] ?? null;
		$classes = 'rooster-lms-card rooster-lms-events__card' . ( empty( $a['showPrice'] ) ? ' is-no-price' : '' );
		$filter  = '';
		if ( null !== $facet ) {
			$filter = ' data-f-category="' . esc_attr( implode( ' ', array_map( 'intval', (array) $facet['category'] ) ) ) . '" data-f-trainer="' . esc_attr( implode( ' ', array_map( 'intval', (array) $facet['trainer'] ) ) ) . '"'
				. ' data-f-city="' . esc_attr( (string) $facet['city'] ) . '" data-f-month="' . esc_attr( (string) $facet['month'] ) . '"' . ( empty( $facet['hidden'] ) ? '' : ' hidden' );
		}
		$html = '<li class="rooster-lms-events__item" id="rl-ev-' . esc_attr( (string) $e->id() ) . '" data-occurrence="' . esc_attr( (string) $e->id() ) . '" data-delivery="' . esc_attr( $e->delivery()->slug() ) . '" data-cta="' . esc_attr( $cta['kind'] ) . '"' . $filter . '>'
			. '<article class="' . esc_attr( $classes ) . '">';
		$date = self::date_tile( $e );
		$plain = 'prospectus' === ( $a['design'] ?? '' ) && 'list' === ( $a['view'] ?? '' );
		if ( ! $plain && is_array( $image ) && '' !== (string) ( $image['src'] ?? '' ) ) {
			$html .= '<figure class="rooster-lms-events__media"><img class="rooster-lms-events__image" src="' . esc_url( (string) $image['src'] ) . '" alt="' . esc_attr( (string) $image['alt'] ) . '"'
				. ( (int) $image['width'] > 0 ? ' width="' . esc_attr( (string) (int) $image['width'] ) . '" height="' . esc_attr( (string) (int) $image['height'] ) . '"' : '' )
				. ' loading="lazy" decoding="async" />' . $date . '</figure>';
			$date  = '';
		}
		$html  .= '<div class="rooster-lms-card__body">' . $date
			. '<p class="rooster-lms-events__kind">' . self::kind( $e ) . '</p>'
			. '<h' . $level . ' class="rooster-lms-events__title">' . $name . '</h' . $level . '>';
		$course = (string) ( $post['course_title'] ?? '' );
		if ( '' !== $course && $course !== $title ) {
			$html .= '<p class="rooster-lms-events__course">' . esc_html( $course ) . '</p>';
		}
		$html .= '<dl class="rooster-lms-events__facts"><dt>' . esc_html__( 'When', 'rooster-lms' ) . '</dt>'
			. '<dd class="rooster-lms-events__when">' . self::time( $e, $e->occurrence->start(), true )
			. '<span class="rooster-lms-events__sub"><span class="rooster-lms-events__duration">' . esc_html( LiveMarkup::duration( $e->session->duration_min ) ) . '</span>'
			. '<span class="rooster-lms-events__zone" data-rl-ev-zone hidden></span></span></dd>';
		if ( Delivery::ONLINE !== $e->delivery() && null !== $e->venue ) {
			$html .= '<dt>' . esc_html__( 'Where', 'rooster-lms' ) . '</dt><dd class="rooster-lms-events__venue">' . esc_html( $e->venue_line() ) . '</dd>';
		}
		$cta_html = $cta['html'];
		if ( 'buy' === $cta['kind'] && 1 === preg_match( '#<p class="rooster-lms-buy__price">(.*?)</p>#s', $cta_html, $m ) ) {
			$cta_html = str_replace( $m[0], '', $cta_html );
			if ( ! empty( $a['showPrice'] ) ) {
				$html .= '<dt>' . esc_html__( 'Price', 'rooster-lms' ) . '</dt><dd class="rooster-lms-events__price">' . $m[1] . '</dd>';
			}
		}
		$html .= '</dl>';
		if ( $e->more_count > 0 ) {
			$html .= self::more( $e );
		}
		if ( ! empty( $a['showPlaces'] ) ) {
			$html .= self::seats( $e );
		}
		$html .= Notify::notice( $e->id(), $e->course_id )
			. '<div class="rooster-lms-events__actions">' . $cta_html . ' ' . self::calendar_menu( $e, $post, $user ) . ' ' . self::subscribe_menu( $e, $post, $user ) . '</div>'
			. '</div></article></li>';
		return $html;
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
			. '<td class="rooster-lms-events__day"><time datetime="' . esc_attr( $utc( $start ) ) . '" data-rl-ev-format="day"' . $attrs . '>' . esc_html( (string) wp_date( __( 'D j M', 'rooster-lms' ), $ts, $zone ) ) . '</time></td>'
			. '<th scope="row" class="rooster-lms-events__what">' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) )
			. ( '' !== $course && $course !== $title ? '<small class="rooster-lms-events__note">' . esc_html( $course ) . '</small>' : '' ) . '</th>'
			. '<td class="rooster-lms-events__time"><time datetime="' . esc_attr( $utc( $start ) ) . '" data-end="' . esc_attr( $utc( $e->occurrence->end() ) ) . '" data-rl-ev-format="range"' . $attrs . '>'
			/* translators: 1: a session's start time, 2: its end time (e.g. "18:00 to 19:00"). */
			. esc_html( sprintf( __( '%1$s to %2$s', 'rooster-lms' ), (string) wp_date( $time, $ts, $zone ), (string) wp_date( $time, $e->occurrence->end()->getTimestamp(), $zone ) ) ) . '</time></td>'
			. '<td class="rooster-lms-events__room">' . esc_html( self::room( $e ) ) . '</td>'
			. '<td class="rooster-lms-events__who">' . esc_html( implode( ', ', array_column( $teachers, 'name' ) ) ) . '</td>'
			. self::seats_cell( $e, ! empty( $a['showPlaces'] ) )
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
			return '<td class="rooster-lms-events__seats is-full">' . esc_html( $text ) . '</td>';
		}
		/* translators: %s: seats left. */
		$text = sprintf( _n( '%s seat left', '%s seats left', $left, 'rooster-lms' ), Format::number( $left ) );
		return '<td class="rooster-lms-events__seats' . ( $left <= 5 ? ' is-low' : '' ) . '">' . esc_html( $text ) . '</td>';
	}

	private static function fee( Event $e, EventOffers $offers ): string {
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

	public static function date_tile( Event $e ): string {
		$start = $e->occurrence->start()->getTimestamp();
		return '<p class="rooster-lms-events__date" aria-hidden="true"><b>' . esc_html( Format::number( (int) wp_date( 'j', $start, $e->zone() ) ) ) . '</b>'
			. '<span>' . esc_html( (string) wp_date( 'M', $start, $e->zone() ) ) . '</span></p>';
	}

	public static function seats( Event $e ): string {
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
		$bar = null !== $cap && $cap > 0 ? '<progress class="rooster-lms-events__bar" max="' . esc_attr( (string) $cap ) . '" value="' . esc_attr( (string) ( $cap - max( 0, $left ) ) ) . '" aria-hidden="true"></progress>' : '';
		return '<p class="' . esc_attr( $class ) . '"><span>' . esc_html( $text ) . '</span>' . $bar . '</p>';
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
		return '<time datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $start->getTimestamp() ) ) . '" data-rl-ev-time data-tz="' . esc_attr( $e->zone()->getName() ) . '"'
			. ( $end ? ' data-end="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->end()->getTimestamp() ) ) . '"' : '' ) . '>'
			. esc_html( LiveMarkup::when( $e->session, $start ) ) . '</time>';
	}

	private static function more( Event $e ): string {
		$items = '';
		foreach ( $e->more as $start ) {
			$items .= '<li>' . self::time( $e, new \DateTimeImmutable( $start, new \DateTimeZone( 'UTC' ) ) ) . '</li>';
		}
		$rest = $e->more_count - count( $e->more );
		if ( $rest > 0 ) {
			/* translators: %s: number of further dates. */
			$items .= '<li>' . esc_html( sprintf( _n( 'and %s more date', 'and %s more dates', $rest, 'rooster-lms' ), Format::number( $rest ) ) ) . '</li>';
		}
		/* translators: %s: number of further dates. */
		return '<details class="rooster-lms-events__more"><summary>' . esc_html( sprintf( _n( '%s more date', '%s more dates', $e->more_count, 'rooster-lms' ), Format::number( $e->more_count ) ) ) . '</summary><ul>' . $items . '</ul></details>';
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
			$head .= '<th scope="col"><abbr title="' . esc_attr( $full ) . '">' . esc_html( $short ) . '</abbr></th>';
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
				$time   = '<time datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->start()->getTimestamp() ) ) . '" data-rl-ev-time data-rl-ev-short data-tz="' . esc_attr( $e->zone()->getName() ) . '">'
					. esc_html( (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $e->occurrence->start()->getTimestamp(), $e->zone() ) . ' (' . LiveMarkup::city( $e->zone()->getName() ) . ')' ) . '</time>';
				$text   = $time . ' <span class="rooster-lms-events__cal-title">' . esc_html( (string) ( $post['title'] ?? '' ) ) . '</span>';
				$items .= '<li>' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . $text . '</a>' : $text ) . '</li>';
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
			. '<table class="rooster-lms-events__month"><caption>' . esc_html( $caption ) . '</caption><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table>' . $none . '</div>';
	}

	public static function filters( EventQuery $q, array $a, array $facets, \DateTimeImmutable $now, bool $local = false ): string {
		$fields = '';
		$f      = static fn( string $key ): string => ' data-rl-ev-f="' . esc_attr( $key ) . '"';
		$set    = false;
		if ( array() !== $facets['categories'] ) {
			$fields .= Markup::select( EventQuery::ARG_CATEGORY, __( 'Category', 'rooster-lms' ), array( '' => __( 'All categories', 'rooster-lms' ) ) + $facets['categories'], $q->filter_term > 0 ? (string) $q->filter_term : '', $f( 'category' ) );
			$set     = $set || $q->filter_term > 0;
		}
		if ( '' === (string) ( $a['delivery'] ?? '' ) && count( $facets['deliveries'] ) > 1 ) {
			$options = array( '' => __( 'Any way', 'rooster-lms' ) );
			foreach ( $facets['deliveries'] as $slug ) {
				$options[ $slug ] = self::delivery_label( (string) $slug );
			}
			$fields .= Markup::select( EventQuery::ARG_DELIVERY, __( 'How', 'rooster-lms' ), $options, $q->delivery, ' data-rl-ev-f="delivery"' );
			$set     = $set || '' !== $q->delivery;
		}
		if ( '' === (string) ( $a['city'] ?? '' ) && array() !== $facets['cities'] ) {
			$fields .= Markup::select( EventQuery::ARG_CITY, __( 'City', 'rooster-lms' ), array( '' => __( 'Any city', 'rooster-lms' ) ) + array_combine( $facets['cities'], $facets['cities'] ), $q->city, $f( 'city' ) );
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
			$fields .= Markup::select( EventQuery::ARG_MONTH, __( 'Month', 'rooster-lms' ), $months, $q->month, $f( 'month' ) );
			$set     = $set || '' !== $q->month;
		}
		if ( 0 === (int) ( $a['trainer'] ?? 0 ) && array() !== $facets['trainers'] ) {
			$fields .= Markup::select( EventQuery::ARG_TRAINER, __( 'Trainer', 'rooster-lms' ), array( '' => __( 'Any trainer', 'rooster-lms' ) ) + $facets['trainers'], $q->trainer > 0 ? (string) $q->trainer : '', $f( 'trainer' ) );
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
			$links .= '<li><a rel="prev" href="' . esc_url( $url ) . '">' . esc_html__( 'Earlier dates', 'rooster-lms' ) . '</a></li>';
		}
		/* translators: %s: page number. */
		$links .= '<li><span aria-current="page">' . esc_html( sprintf( __( 'Page %s', 'rooster-lms' ), Format::number( $page ) ) ) . '</span></li>';
		if ( $next ) {
			$links .= '<li><a rel="next" href="' . esc_url( Request::url( array( EventQuery::ARG_PAGE => $page + 1 ), array( Notify::ARG_OUTCOME, Notify::FIELD_OCCURRENCE ) ) ) . '">' . esc_html__( 'Later dates', 'rooster-lms' ) . '</a></li>';
		}
		return '<nav class="rooster-lms-pager rooster-lms-events__pager" aria-label="' . esc_attr__( 'Pages', 'rooster-lms' ) . '"><ul>' . $links . '</ul></nav>';
	}

	public static function delivery_label( string $slug ): string {
		return match ( $slug ) {
			'in_person' => __( 'In person', 'rooster-lms' ),
			'hybrid' => __( 'Hybrid', 'rooster-lms' ),
			default => __( 'Online', 'rooster-lms' ),
		};
	}
}
