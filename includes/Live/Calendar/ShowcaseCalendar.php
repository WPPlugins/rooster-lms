<?php

namespace RoosterLMS\Live\Calendar;

use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Events\Cta;
use RoosterLMS\Events\Event;
use RoosterLMS\Events\EventOffers;
use RoosterLMS\Events\EventQuery;

defined( 'ABSPATH' ) || exit;

final class ShowcaseCalendar {

	public const VIEWS = array( 'month', 'week', 'day', 'list' );

	public const DEFAULT_VIEWS = array( 'month', 'week', 'list' );

	public static function views( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = array_map( 'trim', explode( ',', $raw ) );
		}
		if ( ! is_array( $raw ) ) {
			$raw = self::DEFAULT_VIEWS;
		}
		$raw[] = 'list';
		return array_values( array_filter( self::VIEWS, static fn( string $v ): bool => in_array( $v, $raw, true ) ) );
	}

	public static function view( $raw, array $views ): string {
		$view = is_string( $raw ) ? $raw : '';
		return in_array( $view, $views, true ) ? $view : ( $views[0] ?? 'list' );
	}

	public static function html( array $a, EventQuery $q, array $events, array $posts, EventOffers $offers, int $user, \DateTimeImmutable $now, string $fallback ): string {
		$zone    = wp_timezone();
		$month   = '' !== $q->month ? $q->month : $now->setTimezone( $zone )->format( 'Y-m' );
		$first   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $month . '-01', $zone );
		$current = \DateTimeImmutable::createFromFormat( '!Y-m-d', $now->setTimezone( $zone )->format( 'Y-m' ) . '-01', $zone );
		if ( false === $first || false === $current ) {
			return $fallback;
		}
		$views   = self::views( $a['calendarViews'] ?? null );
		$filters = CalendarFilters::from_array(
			array(
				'courses'    => $q->course_posts,
				'categories' => $q->term_ids,
				'category'   => $q->filter_term,
				'delivery'   => $q->delivery,
				'city'       => $q->city,
				'trainer'    => $q->trainer,
			)
		);
		$config  = CalendarMarkup::config(
			'showcase',
			new CalendarScope( CalendarScope::PUBLIC, $user ),
			$filters,
			array(
				'views'        => $views,
				'view'         => self::view( $a['calendarView'] ?? null, $views ),
				'date'         => $first->format( 'Y-m-d' ),
				'window'       => array(
					'from' => $current->format( 'Y-m-d' ),
					'to'   => $current->modify( '+' . max( 1, (int) ( $a['months'] ?? 3 ) ) . ' months' )->format( 'Y-m-d' ),
				),
				'headingLevel' => min( 4, max( 2, (int) ( $a['headingLevel'] ?? 2 ) + 1 ) ),
			)
		);
		$config  = CalendarMarkup::with_range(
			$config,
			array(
				'range'     => array(
					'start' => $first->format( 'Y-m-d\TH:i:sP' ),
					'end'   => $first->modify( '+1 month' )->format( 'Y-m-d\TH:i:sP' ),
				),
				'events'    => self::events( $events, $posts, $offers, $user, $now ),
				'truncated' => count( $events ) >= EventQuery::MONTH_LIMIT,
			)
		);
		$base   = CalendarMarkup::id( 'showcase' );
		$taken  = count( array_filter( array_keys( CalendarAssets::instances() ), static fn( $id ): bool => str_starts_with( (string) $id, $base ) ) );
		$suffix = $taken > 0 ? (string) ( $taken + 1 ) : '';
		return CalendarMarkup::container( CalendarMarkup::id( 'showcase', $suffix ), $config, $fallback );
	}

	public static function events( array $events, array $posts, EventOffers $offers, int $user, \DateTimeImmutable $now ): array {
		$out = array();
		foreach ( $events as $e ) {
			if ( $e->cancelled() ) {
				continue;
			}
			$post  = $posts[ $e->id() ] ?? array();
			$page  = (string) ( $post['url'] ?? '' );
			$s     = $e->session;
			$venue = null;
			if ( null !== $e->venue && (int) ( $e->venue['id'] ?? 0 ) > 0 ) {
				$venue = array(
					'id'   => (int) $e->venue['id'],
					'name' => (string) ( $e->venue['name'] ?? '' ),
					'city' => (string) ( $e->venue['city'] ?? '' ),
				);
			}
			$out[] = CalendarPayload::event(
				array(
					'id'        => $e->id(),
					'session'   => $s->id,
					'title'     => (string) ( $post['title'] ?? '' ),
					'start'     => gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->start()->getTimestamp() ),
					'end'       => gmdate( 'Y-m-d\TH:i:s\Z', $e->occurrence->end()->getTimestamp() ),
					'allDay'    => false,
					'zone'      => $e->zone()->getName(),
					'city'      => LiveMarkup::city( $e->zone()->getName() ),
					'provider'  => $s->provider->slug(),
					'delivery'  => $e->delivery()->slug(),
					'placement' => $s->placement->slug(),
					'recurring' => '' !== $s->rrule,
					'cancelled' => false,
					'course'    => $e->course_id > 0 ? array(
						'id'    => $e->course_id,
						'title' => (string) ( $post['course_title'] ?? '' ),
						'url'   => (string) ( $post['course_url'] ?? '' ),
					) : null,
					'category'  => $e->category,
					'venue'     => $venue,
					'url'       => $page,
					'edit'      => '',
					'cta'       => self::cta( $e, $post, $user, $offers, $now ),
				)
			);
		}
		return $out;
	}

	public static function cta( Event $e, array $post, int $user, EventOffers $offers, \DateTimeImmutable $now ): ?array {
		$page   = (string) ( $post['url'] ?? '' );
		$choice = Cta::choose( $e, $post, $user, $offers, $now, 'link', $page );
		$kind   = (string) ( $choice['kind'] ?? '' );
		if ( ! in_array( $kind, CalendarPayload::CTA_KINDS, true ) ) {
			return null;
		}
		$url = '';
		if ( 'notify' !== $kind && 1 === preg_match( '/href="([^"]+)"/', (string) ( $choice['html'] ?? '' ), $m ) ) {
			$url = html_entity_decode( $m[1], ENT_QUOTES );
		}
		if ( '' === $url ) {
			$url = in_array( $kind, array( 'buy', 'enrol' ), true ) ? (string) ( $post['course_url'] ?? '' ) : $page;
		}
		if ( '' === $url ) {
			return null;
		}
		$labels = array(
			'join'   => __( 'Join', 'rooster-lms' ),
			'lesson' => __( 'Open the lesson', 'rooster-lms' ),
			'rsvp'   => __( 'Your RSVP', 'rooster-lms' ),
			'buy'    => __( 'Buy now', 'rooster-lms' ),
			'enrol'  => __( 'Enrol free', 'rooster-lms' ),
			'notify' => __( 'Notify me', 'rooster-lms' ),
			'apply'  => (string) ( $choice['label'] ?? '' ),
		);
		return array(
			'kind'  => $kind,
			'label' => $labels[ $kind ],
			'url'   => $url,
		);
	}
}
