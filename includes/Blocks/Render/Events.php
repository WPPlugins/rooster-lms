<?php

namespace RoosterLMS\Blocks\Render;

use RoosterLMS\Blocks\BlockRegistry;
use RoosterLMS\Blocks\Interactivity;
use RoosterLMS\Blocks\Markup;
use RoosterLMS\Blocks\Request;
use RoosterLMS\Core\Clock;
use RoosterLMS\Events\Cards;
use RoosterLMS\Events\Cta;
use RoosterLMS\Events\Event;
use RoosterLMS\Events\EventOffers;
use RoosterLMS\Events\EventPosts;
use RoosterLMS\Events\EventQuery;
use RoosterLMS\Events\EventRepository;
use RoosterLMS\Events\Facets;
use RoosterLMS\Events\JsonLd;
use RoosterLMS\Live\Calendar\ShowcaseCalendar;

defined( 'ABSPATH' ) || exit;

final class Events {

	public const NAME = 'events';

	public const SHORTCODE = 'rooster_lms_events';

	public static function attributes( array $attributes ): array {
		$view = (string) ( $attributes['view'] ?? 'grid' );
		$text = static fn( string $key ): string => isset( $attributes[ $key ] ) && is_scalar( $attributes[ $key ] ) ? trim( sanitize_text_field( (string) $attributes[ $key ] ) ) : '';
		$bool = static fn( string $key, bool $default_value ): bool => isset( $attributes[ $key ] ) ? (bool) filter_var( $attributes[ $key ], FILTER_VALIDATE_BOOLEAN ) : $default_value;
		$views = ShowcaseCalendar::views( $attributes['calendarViews'] ?? null );
		return array(
			'view'          => in_array( $view, array( 'list', 'grid', 'calendar' ), true ) ? $view : 'grid',
			'count'         => max( 1, min( EventQuery::MAX_PER_PAGE, (int) ( $attributes['count'] ?? 9 ) ) ),
			'categories'    => implode( ',', EventQuery::ids( $attributes['categories'] ?? '' ) ),
			'courses'       => implode( ',', EventQuery::ids( $attributes['courses'] ?? '' ) ),
			'delivery'      => EventQuery::delivery( $text( 'delivery' ) ),
			'city'          => EventQuery::city( $text( 'city' ) ),
			'trainer'       => max( 0, (int) ( $attributes['trainer'] ?? 0 ) ),
			'months'        => max( 1, min( EventQuery::MAX_MONTHS, (int) ( $attributes['months'] ?? 3 ) ) ),
			'showFilters'   => $bool( 'showFilters', true ),
			'applyOnChange' => $bool( 'applyOnChange', false ),
			'showPrice'     => $bool( 'showPrice', true ),
			'showPlaces'    => $bool( 'showPlaces', true ),
			'ctaStyle'      => 'link' === ( $attributes['ctaStyle'] ?? '' ) ? 'link' : 'button',
			'phoneLayout'   => 'stack' === ( $attributes['phoneLayout'] ?? '' ) ? 'stack' : 'swipe',
			'showPager'     => $bool( 'showPager', true ),
			'heading'       => $text( 'heading' ),
			'showHeading'   => $bool( 'showHeading', true ),
			'headingLevel'  => max( 2, min( 4, (int) ( $attributes['headingLevel'] ?? 2 ) ) ),
			'group'         => 'series' === ( $attributes['group'] ?? '' ) ? 'series' : 'occurrence',
			'calendarViews' => $views,
			'calendarView'  => ShowcaseCalendar::view( $attributes['calendarView'] ?? null, $views ),
		);
	}

	public static function default_heading(): string {
		return __( 'Upcoming live lessons', 'rooster-lms' );
	}

	public static function render( array $attributes, string $content = '', ?\WP_Block $block = null ): string {
		unset( $content );
		$a    = self::attributes( $attributes );
		$user = get_current_user_id();
		if ( $user > 0 ) {
			Interactivity::no_page_cache();
		}
		self::enqueue();
		$now = new \DateTimeImmutable( '@' . Clock::timestamp() );
		$q   = EventQuery::from_block( $a );
		$who = $user > 0 ? EventRepository::VIEWER : EventRepository::GUEST;
		$nav = array( '', '' );
		if ( 'calendar' === $a['view'] ) {
			$month  = '' !== $q->month ? $q->month : $now->setTimezone( wp_timezone() )->format( 'Y-m' );
			$q      = $q->with(
				array(
					'month'  => $month,
					'series' => false,
					'months' => EventQuery::MAX_MONTHS,
				)
			);
			$events = EventRepository::find( $q, $user, $now, $who, false, EventQuery::MONTH_LIMIT, 0 );
			$next   = false;
			$nav    = self::month_nav( $month, $now, (int) $a['months'] );
		} else {
			$events = EventRepository::find( $q, $user, $now, $who );
			$next   = count( $events ) > $q->per_page;
			$events = array_slice( $events, 0, $q->per_page );
		}
		$filters = $a['showFilters'] && ! Facets::hidden();
		$local   = null;
		if ( $filters && 'calendar' !== $a['view'] && $q->page <= 1 ) {
			list( $events, $next, $local ) = self::local( $a, $q, $events, $next, $user, $now, $who );
		}
		$posts  = EventPosts::of( $events );
		$offers = new EventOffers( $events );
		$extra  = array(
			'data-view'        => $a['view'],
			'data-group'       => $a['group'],
			'class'            => 'rooster-lms-events--' . $a['view'] . ( 'grid' === $a['view'] && 'stack' === $a['phoneLayout'] ? ' rooster-lms-events--stack' : '' ),
			'data-rl-ev-yours' => __( 'Your time', 'rooster-lms' ),
			/* translators: 1: time in the lesson's zone, 2: the city of that zone (e.g. "18:00 in Athens"). */
			'data-rl-ev-at'    => __( '%1$s in %2$s', 'rooster-lms' ),
		);
		$html   = '<div ' . Markup::wrapper( self::NAME, $block, $extra ) . ' data-rl-events>';
		if ( $a['showHeading'] ) {
			$level = (int) $a['headingLevel'];
			$html .= '<h' . $level . ' class="rooster-lms-events__heading">' . esc_html( '' !== $a['heading'] ? $a['heading'] : self::default_heading() ) . '</h' . $level . '>';
		}
		if ( $filters ) {
			$html .= Cards::filters( $q, $a, Facets::choices(), $now, null !== $local );
		}
		if ( 'calendar' === $a['view'] ) {
			$table = Cards::calendar( $events, $posts, (string) $q->month, $nav );
			$html .= ShowcaseCalendar::html( $a, $q, $events, $posts, $offers, $user, $now, $table );
		} elseif ( array() === $events ) {
			$html .= '<p class="rooster-lms-events__none">' . esc_html__( 'No live lessons are coming up.', 'rooster-lms' ) . '</p>';
		} else {
			$return = Request::url( array(), array( 'rl_ev_notify', 'rl_ev_o' ) );
			$html  .= '<ul class="rooster-lms-events__list" role="list">';
			$shown  = 0;
			foreach ( $events as $e ) {
				$post   = $posts[ $e->id() ] ?? array();
				$cta    = Cta::choose( $e, $post, $user, $offers, $now, (string) $a['ctaStyle'], $return );
				$facet  = null === $local ? null : ( $local['cards'][ $e->id() ] ?? null );
				$html  .= Cards::card( $e, $post, $cta, $a, $user, $facet );
				$shown += null === $facet || empty( $facet['hidden'] ) ? 1 : 0;
			}
			$html .= '</ul>';
			if ( null !== $local ) {
				$one = __( '1 live lesson', 'rooster-lms' );
				/* translators: %d: how many live lessons the filters show (2 or more). */
				$many  = __( '%d live lessons', 'rooster-lms' );
				$html .= '<p class="rooster-lms-events__none" data-rl-ev-none' . ( 0 === $shown ? '' : ' hidden' ) . '>' . esc_html__( 'No live lessons match these filters.', 'rooster-lms' ) . '</p>'
					. '<p class="screen-reader-text" role="status" aria-live="polite" data-rl-ev-count data-rl-ev-one="' . esc_attr( $one ) . '" data-rl-ev-many="' . esc_attr( $many ) . '"></p>';
			}
			$html .= $a['showPager'] ? Cards::pager( $q->page, $next ) : '';
		}
		$prices = array();
		foreach ( $events as $e ) {
			$price = $offers->price( $e );
			if ( null !== $price ) {
				$prices[ $e->id() ] = $price;
			}
		}
		JsonLd::queue( $events, $posts, $prices );
		return $html . '</div>';
	}

	private static function local( array $a, EventQuery $q, array $events, bool $next, int $user, \DateTimeImmutable $now, string $who ): array {
		$open     = EventQuery::from_block( $a, false );
		$narrowed = $q->filter_term !== $open->filter_term || $q->delivery !== $open->delivery || $q->city !== $open->city || $q->trainer !== $open->trainer || $q->month !== $open->month;
		$every    = $events;
		if ( $narrowed ) {
			$every = EventRepository::find( $open, $user, $now, $who );
			if ( count( $every ) > $open->per_page ) {
				return array( $events, $next, null );
			}
		} elseif ( $next ) {
			return array( $events, $next, null );
		}
		$kept   = array_flip( array_map( static fn( Event $e ): int => $e->id(), $events ) );
		$facets = Facets::of_courses( array_map( static fn( Event $e ): int => $e->course_id, $every ) );
		$cards  = array();
		foreach ( $every as $e ) {
			$cards[ $e->id() ] = array(
				'category' => $facets[ $e->course_id ]['c'] ?? array(),
				'trainer'  => $facets[ $e->course_id ]['t'] ?? array(),
				'city'     => null !== $e->venue ? (string) ( $e->venue['city'] ?? '' ) : '',
				'month'    => (string) wp_date( 'Y-m', $e->occurrence->start()->getTimestamp(), wp_timezone() ),
				'hidden'   => ! isset( $kept[ $e->id() ] ),
			);
		}
		return array( $every, false, array( 'cards' => $cards ) );
	}

	public static function shortcode( $atts = array() ): string {
		$map   = array(
			'view'            => 'view',
			'count'           => 'count',
			'categories'      => 'categories',
			'courses'         => 'courses',
			'delivery'        => 'delivery',
			'city'            => 'city',
			'trainer'         => 'trainer',
			'months'          => 'months',
			'show_filters'    => 'showFilters',
			'apply_on_change' => 'applyOnChange',
			'show_price'      => 'showPrice',
			'show_places'     => 'showPlaces',
			'cta_style'       => 'ctaStyle',
			'phone_layout'    => 'phoneLayout',
			'show_pager'      => 'showPager',
			'heading'         => 'heading',
			'show_heading'    => 'showHeading',
			'heading_level'   => 'headingLevel',
			'group'           => 'group',
			'calendar_views'  => 'calendarViews',
			'calendar_view'   => 'calendarView',
		);
		$atts  = shortcode_atts( array_fill_keys( array_keys( $map ), null ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$attrs = array();
		foreach ( $map as $key => $attr ) {
			if ( ! is_scalar( $atts[ $key ] ) ) {
				continue;
			}
			$value = sanitize_text_field( (string) $atts[ $key ] );
			if ( in_array( $attr, array( 'count', 'trainer', 'months', 'headingLevel' ), true ) ) {
				$attrs[ $attr ] = (int) $value;
			} elseif ( in_array( $attr, array( 'showFilters', 'showPrice', 'showPlaces', 'showHeading', 'showPager' ), true ) ) {
				$attrs[ $attr ] = (bool) filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			} else {
				$attrs[ $attr ] = $value;
			}
		}
		if ( BlockRegistry::is_registered( self::NAME ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . self::NAME,
					'attrs'        => $attrs,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		return self::render( $attrs );
	}

	public static function enqueue(): void {
		foreach ( array( \RoosterLMS\UI\Assets::UI_BUTTON, \RoosterLMS\UI\Assets::UI_BADGE, \RoosterLMS\UI\Assets::UI_CARD, \RoosterLMS\UI\Assets::UI_FORM ) as $part ) {
			\RoosterLMS\UI\Assets::enqueue_part( $part );
		}
		if ( BlockRegistry::is_registered( self::NAME ) ) {
			wp_enqueue_script_module( generate_block_asset_handle( 'rooster-lms/' . self::NAME, 'viewScriptModule' ) );
		}
	}

	private static function month_nav( string $month, \DateTimeImmutable $now, int $months ): array {
		$zone  = wp_timezone();
		$first = \DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01', $zone );
		if ( false === $first ) {
			return array( '', '' );
		}
		$this_month = $now->setTimezone( $zone )->format( 'Y-m' );
		$last       = \DateTimeImmutable::createFromFormat( '!Y-m-d', $this_month . '-01', $zone );
		$last       = false === $last ? $first : $last->modify( '+' . max( 0, $months - 1 ) . ' months' );
		$prev       = $first->modify( '-1 month' )->format( 'Y-m' );
		$next       = $first->modify( '+1 month' );
		return array( $prev >= $this_month ? $prev : '', $next <= $last ? $next->format( 'Y-m' ) : '' );
	}
}
