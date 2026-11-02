<?php

namespace RoosterLMS\Events;

use RoosterLMS\Content\Delivery;

defined( 'ABSPATH' ) || exit;

final class JsonLd {

	private static array $printed = array();

	private static array $graph = array();

	public static function queue( array $events, array $posts, array $prices = array() ): void {
		foreach ( $events as $e ) {
			if ( isset( self::$printed[ $e->id() ] ) ) {
				continue;
			}
			self::$printed[ $e->id() ] = true;
			self::$graph[]             = self::event( $e, $posts[ $e->id() ] ?? array(), $prices[ $e->id() ] ?? null );
		}
	}

	public static function ld(): array {
		if ( array() === self::$graph ) {
			return array();
		}
		return array(
			'@context' => 'https://schema.org',
			'@graph'   => self::$graph,
		);
	}

	public static function print_footer(): void {
		$ld          = self::ld();
		self::$graph = array();
		if ( array() !== $ld ) {
			wp_print_inline_script_tag( wp_json_encode( $ld, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ), array( 'type' => 'application/ld+json' ) );
		}
	}

	public static function event( Event $e, array $post, ?array $price ): array {
		$zone    = $e->zone();
		$page    = CalendarLinks::assert_public( (string) ( $post['url'] ?? '' ) );
		$history = History::of( $e->id() );
		$status  = $e->cancelled() ? 'EventCancelled' : ( $history['n'] > 0 ? 'EventRescheduled' : 'EventScheduled' );
		$out     = array(
			'@type'               => 'Event',
			'name'                => (string) ( $post['title'] ?? '' ),
			'startDate'           => $e->occurrence->start()->setTimezone( $zone )->format( 'c' ),
			'endDate'             => $e->occurrence->end()->setTimezone( $zone )->format( 'c' ),
			'eventStatus'         => 'https://schema.org/' . $status,
			'eventAttendanceMode' => 'https://schema.org/' . self::mode( $e->delivery() ),
		);
		if ( 'EventRescheduled' === $status && '' !== $history['p'] ) {
			$out['previousStartDate'] = ( new \DateTimeImmutable( $history['p'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'c' );
		}
		if ( '' !== $page ) {
			$out['url'] = $page;
		}
		$location = array();
		if ( Delivery::IN_PERSON !== $e->delivery() && '' !== $page ) {
			$location[] = array(
				'@type' => 'VirtualLocation',
				'url'   => $page,
			);
		}
		if ( Delivery::ONLINE !== $e->delivery() && null !== $e->venue ) {
			$address    = array_filter(
				array(
					'@type'           => 'PostalAddress',
					'streetAddress'   => (string) $e->venue['address'],
					'addressLocality' => (string) $e->venue['city'],
					'addressCountry'  => (string) $e->venue['country'],
				),
				static fn( string $v ): bool => '' !== $v
			);
			$location[] = array(
				'@type'   => 'Place',
				'name'    => (string) $e->venue['name'],
				'address' => $address,
			);
		}
		if ( array() !== $location ) {
			$out['location'] = 1 === count( $location ) ? $location[0] : $location;
		}
		$image = $post['image'] ?? null;
		if ( is_array( $image ) && '' !== (string) ( $image['src'] ?? '' ) ) {
			$out['image'] = array( (string) $image['src'] );
		}
		if ( null !== $price && isset( $price['price'], $price['currency'] ) ) {
			$offer = array(
				'@type'         => 'Offer',
				'price'         => (string) $price['price'],
				'priceCurrency' => (string) $price['currency'],
				'availability'  => 'https://schema.org/' . ( 0 === $e->places_left ? 'SoldOut' : 'InStock' ),
			);
			if ( '' !== $page ) {
				$offer['url'] = $page;
			}
			$out['offers'] = $offer;
		}
		$out['organizer'] = array(
			'@type' => 'Organization',
			'name'  => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'url'   => home_url( '/' ),
		);
		return $out;
	}

	public static function mode( Delivery $delivery ): string {
		return match ( $delivery ) {
			Delivery::IN_PERSON => 'OfflineEventAttendanceMode',
			Delivery::HYBRID    => 'MixedEventAttendanceMode',
			default             => 'OnlineEventAttendanceMode',
		};
	}

	public static function reset(): void {
		self::$printed = array();
		self::$graph   = array();
	}
}
