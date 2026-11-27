<?php

namespace RoosterLMS\Events;

use RoosterLMS\Live\Schedule;

defined( 'ABSPATH' ) || exit;

final class CalendarLinks {

	public const GOOGLE = 'https://calendar.google.com/calendar/render';

	public const OUTLOOK = 'https://outlook.live.com/calendar/0/deeplink/compose';

	public const OFFICE = 'https://outlook.office.com/calendar/0/deeplink/compose';

	public const GOOGLE_SUBSCRIBE = 'https://calendar.google.com/calendar/r';

	public const OUTLOOK_SUBSCRIBE = 'https://outlook.live.com/calendar/0/addfromweb';

	public const OFFICE_SUBSCRIBE = 'https://outlook.office.com/calendar/0/addfromweb';

	public static function google( string $title, \DateTimeImmutable $start, \DateTimeImmutable $end, string $page, string $location, string $zone ): string {
		$args = array(
			'action'   => 'TEMPLATE',
			'text'     => $title,
			'dates'    => self::utc_basic( $start ) . '/' . self::utc_basic( $end ),
			'details'  => self::assert_public( $page ),
			'location' => $location,
			'ctz'      => self::zone( $zone ),
		);
		return self::GOOGLE . '?' . self::query( $args );
	}

	public static function outlook( string $title, \DateTimeImmutable $start, \DateTimeImmutable $end, string $page, string $location, string $zone, bool $office = false ): string {
		$tz   = new \DateTimeZone( self::zone( $zone ) );
		$args = array(
			'path'     => '/calendar/action/compose',
			'rru'      => 'addevent',
			'startdt'  => $start->setTimezone( $tz )->format( 'Y-m-d\TH:i:sP' ),
			'enddt'    => $end->setTimezone( $tz )->format( 'Y-m-d\TH:i:sP' ),
			'subject'  => $title,
			'body'     => self::assert_public( $page ),
			'location' => $location,
		);
		return ( $office ? self::OFFICE : self::OUTLOOK ) . '?' . self::query( $args );
	}

	public static function menu( array $e, string $size = 'sm', bool $split = false, string $variant = 'outline' ): string {
		$start = $e['start'] ?? null;
		$end   = $e['end'] ?? null;
		if ( ! $start instanceof \DateTimeImmutable || ! $end instanceof \DateTimeImmutable ) {
			return '';
		}
		$title    = (string) ( $e['title'] ?? '' );
		$page     = (string) ( $e['page'] ?? '' );
		$location = (string) ( $e['location'] ?? '' );
		$zone     = (string) ( $e['zone'] ?? 'UTC' );
		$items    = array(
			array( __( 'Google Calendar', 'rooster-lms' ), self::google( $title, $start, $end, $page, $location, $zone ), true ),
			array( __( 'Outlook.com', 'rooster-lms' ), self::outlook( $title, $start, $end, $page, $location, $zone ), true ),
			array( __( 'Microsoft 365', 'rooster-lms' ), self::outlook( $title, $start, $end, $page, $location, $zone, true ), true ),
		);
		$ics      = (string) ( $e['ics'] ?? '' );
		if ( $split ) {
			$button = '' === $ics ? '' : \RoosterLMS\UI\Ui::button(
				__( 'Add to calendar', 'rooster-lms' ),
				'outline',
				array(
					'href' => $ics,
					'rel'  => 'nofollow',
					'size' => 'sm' === $size ? 'sm' : '',
				)
			) . ' ';
			return $button . self::details( __( 'More calendars', 'rooster-lms' ), $items, $size, 'rooster-lms-calmenu--date rooster-lms-calmenu--more', '', 'ghost' );
		}
		if ( '' !== $ics ) {
			$items[] = array( __( 'Apple Calendar or other (.ics file)', 'rooster-lms' ), $ics, false );
		}
		return self::details( __( 'Add to calendar', 'rooster-lms' ), $items, $size, 'rooster-lms-calmenu--date', '', $variant );
	}

	public static function subscribe( string $feed, string $name, string $size = 'sm', string $variant = 'outline' ): string {
		if ( '' === $feed ) {
			return '';
		}
		$items = array(
			array( __( 'Google Calendar', 'rooster-lms' ), self::GOOGLE_SUBSCRIBE . '?' . self::query( array( 'cid' => self::webcal( $feed ) ) ), true ),
			array(
				__( 'Outlook.com', 'rooster-lms' ),
				self::OUTLOOK_SUBSCRIBE . '?' . self::query(
					array(
						'url'  => $feed,
						'name' => $name,
					)
				),
				true,
			),
			array(
				__( 'Microsoft 365', 'rooster-lms' ),
				self::OFFICE_SUBSCRIBE . '?' . self::query(
					array(
						'url'  => $feed,
						'name' => $name,
					)
				),
				true,
			),
			array( __( 'Apple Calendar or other', 'rooster-lms' ), self::webcal( $feed ), false ),
		);
		$id    = 'rl-cal-' . substr( md5( $feed ), 0, 8 );
		$copy  = '<li class="rooster-lms-calmenu__copy"><label class="rooster-lms-calmenu__copy-label" for="' . esc_attr( $id ) . '">' . esc_html__( 'Calendar address', 'rooster-lms' ) . '</label>'
			. '<input class="rooster-lms-calmenu__copy-input" type="text" readonly id="' . esc_attr( $id ) . '" value="' . esc_attr( $feed ) . '" />'
			. '<button type="button" class="rooster-lms-button rooster-lms-button--ghost rooster-lms-button--sm" data-rl-copy="' . esc_attr( $id ) . '" data-rl-copied="' . esc_attr__( 'Copied', 'rooster-lms' ) . '" hidden>' . esc_html__( 'Copy link', 'rooster-lms' ) . '</button></li>';
		return self::details( __( 'Subscribe to this course\'s calendar', 'rooster-lms' ), $items, $size, 'rooster-lms-calmenu--subscribe', $copy, $variant );
	}

	public static function webcal( string $feed ): string {
		return (string) preg_replace( '#^https?://#i', 'webcal://', $feed );
	}

	public static function utc_basic( \DateTimeImmutable $t ): string {
		return gmdate( 'Ymd\THis\Z', $t->getTimestamp() );
	}

	public static function assert_public( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return '' !== $host && $host === $home ? $url : '';
	}

	private static function zone( string $zone ): string {
		return Schedule::is_zone( $zone ) ? $zone : 'UTC';
	}

	private static function query( array $args ): string {
		$out = array();
		foreach ( $args as $key => $value ) {
			if ( '' !== (string) $value ) {
				$out[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
			}
		}
		return implode( '&', $out );
	}

	private static function details( string $label, array $items, string $size, string $modifier, string $extra = '', string $variant = 'outline' ): string {
		$list = '';
		foreach ( $items as $item ) {
			$list .= '<li class="rooster-lms-calmenu__item"><a class="rooster-lms-calmenu__choice" href="' . esc_url( $item[1], array( 'http', 'https', 'webcal' ) ) . '" rel="nofollow noopener"' . ( $item[2] ? ' target="_blank"' : '' ) . '>' . esc_html( $item[0] )
				. ( $item[2] ? '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'rooster-lms' ) . '</span>' : '' ) . '</a></li>';
		}
		$button = 'link' === $variant ? 'rooster-lms-calmenu__link' : 'rooster-lms-button rooster-lms-button--' . $variant . ( 'sm' === $size ? ' rooster-lms-button--sm' : '' );
		\RoosterLMS\UI\Assets::enqueue_part( \RoosterLMS\UI\Assets::SCHEDULE );
		return '<details class="rooster-lms-calmenu ' . esc_attr( $modifier ) . '"><summary class="' . esc_attr( $button ) . '">' . esc_html( $label ) . '</summary>'
			. '<ul class="rooster-lms-calmenu__list">' . $list . $extra . '</ul></details>';
	}
}
