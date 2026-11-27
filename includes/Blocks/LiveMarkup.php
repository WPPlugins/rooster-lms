<?php

namespace RoosterLMS\Blocks;

use RoosterLMS\Content\Delivery;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Format;
use RoosterLMS\Live\LiveState;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Rrule;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;
use RoosterLMS\UI\Assets;
use RoosterLMS\UI\Ui;

defined( 'ABSPATH' ) || exit;

final class LiveMarkup {

	public const CANCELLED = 'cancelled';

	public const UNSCHEDULED = 'unscheduled';

	public static function state( Session $s, ?Occurrence $o, \DateTimeImmutable $now ): string {
		if ( SessionState::ACTIVE !== $s->state ) {
			return self::CANCELLED;
		}
		if ( ! $s->is_scheduled() ) {
			return self::UNSCHEDULED;
		}
		if ( null === $o ) {
			return LiveState::ENDED->slug();
		}
		if ( $o->is_cancelled() ) {
			return self::CANCELLED;
		}
		return $o->live_state( $s->join_before_min, $now )->slug();
	}

	public static function instants( Session $s, ?Occurrence $o ): ?array {
		if ( null !== $o ) {
			return array( $o->start(), $o->end() );
		}
		$start = $s->start_utc();
		return null === $start ? null : array( $start, $start->modify( '+' . max( 0, $s->duration_min ) . ' minutes' ) );
	}

	public static function data( Session $s, ?Occurrence $o, string $state, \DateTimeImmutable $now ): array {
		$data = array(
			'data-rl-live'  => '',
			'data-state'    => $state,
			'data-session'  => (string) $s->id,
			'data-provider' => $s->provider->slug(),
		);
		$when = self::instants( $s, $o );
		if ( null !== $when && in_array( $state, array( 'upcoming', 'open', 'running' ), true ) ) {
			$start                   = $when[0]->getTimestamp();
			$data['data-open']       = (string) ( ( $start - max( 0, $s->join_before_min ) * 60 ) * 1000 );
			$data['data-start']      = (string) ( $start * 1000 );
			$data['data-end']        = (string) ( $when[1]->getTimestamp() * 1000 );
			$data['data-now']        = (string) ( $now->getTimestamp() * 1000 );
			$data['data-tz']         = $s->timezone;
			$data['data-occurrence'] = (string) ( null !== $o ? $o->id : 0 );
		}
		return \RoosterLMS\UI\States::beside( $data );
	}

	public static function card( Session $s, ?Occurrence $o, string $title, \DateTimeImmutable $now, array $args = array() ): string {
		self::enqueue();
		$state   = self::state( $s, $o, $now );
		$level   = max( 2, min( 6, (int) ( $args['heading'] ?? 3 ) ) );
		$url     = (string) ( $args['url'] ?? '' );
		$name    = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		$eyebrow = '';
		if ( ! empty( $args['eyebrow'] ) ) {
			$eyebrow = '<p class="rooster-lms-live__eyebrow" data-rl-live-eyebrow data-live="' . esc_attr__( 'Live now', 'rooster-lms' ) . '">'
				. esc_html( 'running' === $state ? __( 'Live now', 'rooster-lms' ) : (string) $args['eyebrow'] ) . '</p>';
		}
		$html = '<div class="rooster-lms-card rooster-lms-live__card"><div class="rooster-lms-card__body">' . $eyebrow
			. '<div class="rooster-lms-live__head"><h' . $level . ' class="rooster-lms-live__title">' . $name . '</h' . $level . '>'
			. self::provider_badge( $s ) . '</div>'
			. self::when_line( $s, $o )
			. self::sub_line( $s )
			. self::repeat_line( $s )
			. '<div class="rooster-lms-live__foot">' . self::status( $s, $o, $state, $now )
			. '<div class="rooster-lms-live__actions">' . self::actions( $s, $o, $state, ! empty( $args['join'] ), 'md', true, $title, $url ) . '</div></div>'
			. self::say() . '</div></div>';
		$root = 'class="' . esc_attr( trim( 'rooster-lms rooster-lms-live ' . (string) ( $args['class'] ?? '' ) ) ) . '"';
		return '<div ' . $root . Ui::attrs( self::data( $s, $o, $state, $now ) ) . '>' . $html . '</div>';
	}

	public static function row( Session $s, ?Occurrence $o, string $title, string $url, bool $join, \DateTimeImmutable $now, bool $calendar = false ): string {
		self::enqueue();
		$state = self::state( $s, $o, $now );
		$when  = self::instants( $s, $o );
		$tile  = '';
		if ( null !== $when ) {
			$zone = self::zone( $s->timezone );
			$tile = '<span class="rooster-lms-live__tile" aria-hidden="true"><span class="rooster-lms-live__tile-month">' . esc_html( (string) wp_date( 'M', $when[0]->getTimestamp(), $zone ) ) . '</span>'
				. '<span class="rooster-lms-live__tile-day">' . esc_html( (string) wp_date( 'j', $when[0]->getTimestamp(), $zone ) ) . '</span></span>';
		} else {
			$tile = '<span class="rooster-lms-live__tile is-empty" data-state="empty" aria-hidden="true"><span class="rooster-lms-live__tile-day">?</span></span>';
		}
		$name = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
		return '<li class="rooster-lms-live rooster-lms-live__row"' . Ui::attrs( self::data( $s, $o, $state, $now ) ) . '>' . $tile
			. '<div class="rooster-lms-live__main"><p class="rooster-lms-live__title">' . $name . ' ' . self::provider_badge( $s ) . '</p>'
			. self::when_line( $s, $o ) . self::status( $s, $o, $state, $now ) . '</div>'
			. '<div class="rooster-lms-live__actions">' . self::actions( $s, $o, $state, $join, 'sm', $calendar, $title, $url ) . '</div>'
			. self::say() . '</li>';
	}

	public static function list( string $rows, string $layout, string $none ): string {
		if ( '' === $rows ) {
			return Markup::notice( $none );
		}
		return '<ul class="rooster-lms-live-list rooster-lms-live-list--' . esc_attr( 'grid' === $layout ? 'grid' : 'list' ) . '">' . $rows . '</ul>';
	}

	public static function flag( Session $s, ?Occurrence $o, \DateTimeImmutable $now, string $join_url ): string {
		self::enqueue();
		$state = self::state( $s, $o, $now );
		$when  = self::instants( $s, $o );
		$text  = null === $when ? self::state_text( self::UNSCHEDULED ) : self::short_when( $s, $when[0] );
		$html  = '<span class="rooster-lms-outline__flag is-live rooster-lms-live"' . Ui::attrs( self::data( $s, $o, $state, $now ) ) . '>'
			. '<span class="rooster-lms-live__dot" aria-hidden="true"></span>'
			. '<span class="rooster-lms-live__flag-label">' . esc_html__( 'Live', 'rooster-lms' ) . '</span> '
			. ( null !== $when ? '<time datetime="' . esc_attr( $when[0]->format( 'Y-m-d\TH:i:s\Z' ) ) . '">' . esc_html( $text ) . '</time>' : esc_html( $text ) )
			. ' <span class="rooster-lms-live__status" data-rl-live-status data-rl-live-quiet>' . esc_html( in_array( $state, array( 'upcoming' ), true ) ? '' : self::state_text( $state ) ) . '</span>';
		if ( '' !== $join_url && in_array( $state, array( 'open', 'running' ), true ) ) {
			$html .= ' <a class="rooster-lms-live__flag-join" href="' . esc_url( $join_url ) . '">' . esc_html__( 'Join', 'rooster-lms' ) . '</a>';
		}
		return $html . self::say() . '</span>';
	}

	public static function when_line( Session $s, ?Occurrence $o ): string {
		$when = self::instants( $s, $o );
		if ( null === $when ) {
			return '<p class="rooster-lms-live__when">' . esc_html__( 'Date to be announced', 'rooster-lms' ) . '</p>';
		}
		$text = self::when( $s, $when[0] );
		if ( $s->is_recurring() && null !== $o ) {
			/* translators: %s: date and time of the next meeting, e.g. "Tue 14 Oct, 18:00 (Athens)". */
			$text = sprintf( __( 'Next: %s', 'rooster-lms' ), $text );
		}
		return '<p class="rooster-lms-live__when"><time datetime="' . esc_attr( $when[0]->format( 'Y-m-d\TH:i:s\Z' ) ) . '">' . esc_html( $text ) . '</time></p>';
	}

	public static function when( Session $s, \DateTimeImmutable $start ): string {
		$zone = self::zone( $s->timezone );
		$ts   = $start->getTimestamp();
		$same = wp_date( 'Y', $ts, $zone ) === wp_date( 'Y', \RoosterLMS\Core\Clock::timestamp(), $zone );
		/* translators: PHP date format of a live session's day, e.g. "Tue 14 Oct". */
		$day = (string) wp_date( $same ? __( 'D j M', 'rooster-lms' ) : __( 'D j M Y', 'rooster-lms' ), $ts, $zone );
		return sprintf(
			/* translators: 1: day (e.g. "Tue 14 Oct"), 2: time, 3: city of the meeting's time zone. */
			__( '%1$s, %2$s (%3$s)', 'rooster-lms' ),
			$day,
			(string) wp_date( (string) get_option( 'time_format', 'H:i' ), $ts, $zone ),
			self::city( $s->timezone )
		);
	}

	public static function short_when( Session $s, \DateTimeImmutable $start ): string {
		$zone = self::zone( $s->timezone );
		$ts   = $start->getTimestamp();
		return sprintf(
			/* translators: 1: day (e.g. "14 Oct"), 2: time, 3: city of the meeting's time zone. */
			__( '%1$s, %2$s (%3$s)', 'rooster-lms' ),
			(string) wp_date( __( 'j M', 'rooster-lms' ), $ts, $zone ),
			(string) wp_date( (string) get_option( 'time_format', 'H:i' ), $ts, $zone ),
			self::city( $s->timezone )
		);
	}

	public static function city( string $tz ): string {
		$parts = explode( '/', $tz );
		return str_replace( '_', ' ', (string) end( $parts ) );
	}

	public static function recurrence( Session $s ): string {
		try {
			$rule = Rrule::parse( $s->rrule );
		} catch ( \InvalidArgumentException $e ) {
			return '';
		}
		if ( null === $rule ) {
			return '';
		}
		$n = $rule->interval;
		switch ( $rule->freq ) {
			case Rrule::DAILY:
				/* translators: %s: number of days. */
				$text = 1 === $n ? __( 'Every day', 'rooster-lms' ) : sprintf( _n( 'Every %s day', 'Every %s days', $n, 'rooster-lms' ), Format::number( $n ) );
				break;
			case Rrule::WEEKLY:
				$days = wp_sprintf( '%l', array_map( array( self::class, 'weekday' ), $rule->weekdays ) );
				$text = 1 === $n
					/* translators: %s: weekdays, e.g. "Monday and Wednesday". */
					? sprintf( __( 'Every week on %s', 'rooster-lms' ), $days )
					/* translators: 1: number of weeks, 2: weekdays. */
					: sprintf( _n( 'Every %1$s week on %2$s', 'Every %1$s weeks on %2$s', $n, 'rooster-lms' ), Format::number( $n ), $days );
				break;
			default:
				if ( null !== $rule->month_week && array() !== $rule->weekdays ) {
					$which = self::ordinal( $rule->month_week ) . ' ' . self::weekday( (string) $rule->weekdays[0] );
				} else {
					/* translators: %s: day of the month (1-31). */
					$which = sprintf( __( 'day %s', 'rooster-lms' ), Format::number( (int) $rule->month_day ) );
				}
				$text = 1 === $n
					/* translators: %s: "the second Tuesday" or "day 15". */
					? sprintf( __( 'Every month on %s', 'rooster-lms' ), $which )
					/* translators: 1: number of months, 2: "the second Tuesday" or "day 15". */
					: sprintf( _n( 'Every %1$s month on %2$s', 'Every %1$s months on %2$s', $n, 'rooster-lms' ), Format::number( $n ), $which );
		}
		if ( null !== $rule->count ) {
			/* translators: 1: recurrence, 2: number of meetings. */
			$text = sprintf( _n( '%1$s, %2$s time', '%1$s, %2$s times', $rule->count, 'rooster-lms' ), $text, Format::number( $rule->count ) );
		} elseif ( null !== $rule->until ) {
			/* translators: 1: recurrence, 2: last date. */
			$text = sprintf( __( '%1$s, until %2$s', 'rooster-lms' ), $text, (string) wp_date( (string) get_option( 'date_format' ), $rule->until->getTimestamp(), self::zone( $s->timezone ) ) );
		}
		return $text;
	}

	public static function duration( int $minutes ): string {
		$minutes = max( 0, $minutes );
		if ( $minutes < 60 ) {
			/* translators: %s: number of minutes. */
			return sprintf( __( '%s min', 'rooster-lms' ), Format::number( $minutes ) );
		}
		$h = intdiv( $minutes, 60 );
		$m = $minutes % 60;
		return 0 === $m
			/* translators: %s: number of hours. */
			? sprintf( __( '%s h', 'rooster-lms' ), Format::number( $h ) )
			/* translators: 1: hours, 2: minutes. */
			: sprintf( __( '%1$s h %2$s min', 'rooster-lms' ), Format::number( $h ), Format::number( $m ) );
	}

	public static function state_text( string $state, int $seconds = 0 ): string {
		switch ( $state ) {
			case 'upcoming':
				/* translators: %s: time left, e.g. "2 days", "3 hours" or "12:05". */
				return sprintf( __( 'Starts in %s', 'rooster-lms' ), self::left( $seconds ) );
			case 'open':
				return __( 'Open: join now', 'rooster-lms' );
			case 'running':
				return __( 'Live now', 'rooster-lms' );
			case 'ended':
				return __( 'Ended', 'rooster-lms' );
			case self::CANCELLED:
				return __( 'Cancelled', 'rooster-lms' );
			default:
				return __( 'Unscheduled', 'rooster-lms' );
		}
	}

	public static function left( int $seconds ): string {
		$seconds = max( 0, $seconds );
		if ( $seconds >= DAY_IN_SECONDS ) {
			$n = intdiv( $seconds, DAY_IN_SECONDS );
			/* translators: %s: number of days. */
			return sprintf( _n( '%s day', '%s days', $n, 'rooster-lms' ), Format::number( $n ) );
		}
		if ( $seconds >= HOUR_IN_SECONDS ) {
			$n = intdiv( $seconds, HOUR_IN_SECONDS );
			/* translators: %s: number of hours. */
			return sprintf( _n( '%s hour', '%s hours', $n, 'rooster-lms' ), Format::number( $n ) );
		}
		return sprintf( '%02d:%02d', intdiv( $seconds, 60 ), $seconds % 60 );
	}

	public static function provider_label( Session $s ): string {
		switch ( $s->provider ) {
			case ProviderKey::ZOOM:
				return __( 'Zoom', 'rooster-lms' );
			case ProviderKey::EROOM:
				return __( 'eRoom', 'rooster-lms' );
			case ProviderKey::MEET:
				return __( 'Google Meet', 'rooster-lms' );
			case ProviderKey::TEAMS:
				return __( 'Microsoft Teams', 'rooster-lms' );
			default:
				$host = (string) wp_parse_url( $s->join_url, PHP_URL_HOST );
				if ( str_ends_with( $host, 'meet.google.com' ) ) {
					return __( 'Google Meet', 'rooster-lms' );
				}
				if ( str_ends_with( $host, 'teams.microsoft.com' ) || str_ends_with( $host, 'teams.live.com' ) ) {
					return __( 'Microsoft Teams', 'rooster-lms' );
				}
				if ( str_ends_with( $host, 'zoom.us' ) ) {
					return __( 'Zoom', 'rooster-lms' );
				}
				if ( str_ends_with( $host, 'webex.com' ) ) {
					return __( 'Webex', 'rooster-lms' );
				}
				return __( 'Online meeting', 'rooster-lms' );
		}
	}

	public static function enqueue(): void {
		Assets::enqueue_live();
	}

	private static function provider_badge( Session $s ): string {
		return '<span class="rooster-lms-badge rooster-lms-badge--secondary rooster-lms-badge--sm rooster-lms-live__provider">' . esc_html( self::mode_label( $s ) ) . '</span>';
	}

	public static function mode_label( Session $s ): string {
		if ( Delivery::IN_PERSON !== $s->delivery && Delivery::HYBRID !== $s->delivery ) {
			return self::provider_label( $s );
		}
		$venue = self::venue( $s );
		$place = '' !== $venue['name'] ? sprintf(
			/* translators: %s: venue name. */
			__( 'In person · %s', 'rooster-lms' ),
			$venue['name']
		) : __( 'In person', 'rooster-lms' );
		return Delivery::HYBRID === $s->delivery ? $place . ' · ' . self::provider_label( $s ) : $place;
	}

	private static function venue( Session $s ): array {
		$none = array(
			'name'    => '',
			'address' => '',
			'map_url' => '',
		);
		if ( $s->venue_id <= 0 ) {
			return $none;
		}
		$venue = Services::venue_repo()->get( $s->venue_id );
		$names = Services::venue_repo()->names( array( $s->venue_id ) )[ $s->venue_id ] ?? null;
		return null === $venue ? $none : array(
			'name'    => (string) ( $names['name'] ?? $venue->name ),
			'address' => (string) ( $names['address'] ?? $venue->address ),
			'map_url' => $venue->map_url,
		);
	}

	private static function sub_line( Session $s ): string {
		return '<p class="rooster-lms-live__sub"><span class="rooster-lms-live__duration">' . esc_html( self::duration( $s->duration_min ) ) . '</span>'
			. '<span class="rooster-lms-live__local" data-rl-live-local></span></p>';
	}

	private static function repeat_line( Session $s ): string {
		$text = self::recurrence( $s );
		return '' === $text ? '' : '<p class="rooster-lms-live__repeat">' . esc_html( $text ) . '</p>';
	}

	private static function status( Session $s, ?Occurrence $o, string $state, \DateTimeImmutable $now ): string {
		$when    = self::instants( $s, $o );
		$seconds = null === $when ? 0 : $when[0]->getTimestamp() - $now->getTimestamp();
		return '<p class="rooster-lms-live__status" data-rl-live-status>' . esc_html( self::state_text( $state, $seconds ) ) . '</p>';
	}

	private static function actions( Session $s, ?Occurrence $o, string $state, bool $join, string $size, bool $calendar = true, string $title = '', string $page = '' ): string {
		$html   = '';
		$online = Delivery::IN_PERSON !== $s->delivery;
		if ( ! $online && in_array( $state, array( 'upcoming', 'open', 'running' ), true ) ) {
			$venue = self::venue( $s );
			if ( '' !== $venue['map_url'] ) {
				$html .= Ui::button(
					__( 'Directions', 'rooster-lms' ),
					'outline',
					array_filter(
						array(
							'href'   => $venue['map_url'],
							'target' => '_blank',
							'rel'    => 'noopener',
							'size'   => 'sm' === $size ? 'sm' : '',
						)
					)
				);
			}
		}
		if ( $online && $join && null !== $o && in_array( $state, array( 'upcoming', 'open', 'running' ), true ) ) {
			$url   = LiveData::join_url( $s, $o->id );
			$attrs = array(
				'href'              => $url,
				'data-href'         => $url,
				'data-rl-live-join' => '',
				'disabled'          => 'upcoming' === $state,
				'rel'               => 'nofollow',
			);
			if ( 'sm' === $size ) {
				$attrs['size'] = 'sm';
			}
			$opens = 'upcoming' === $state ? '<span class="rooster-lms-live__opens" data-rl-live-opens>' . esc_html( self::opens_text( $s ) ) . '</span>' : '';
			$html .= Ui::button( __( 'Join', 'rooster-lms' ), 'primary', $attrs ) . $opens;
		}
		if ( $calendar && $s->is_scheduled() && in_array( $state, array( 'upcoming', 'open', 'running' ), true ) ) {
			$when  = self::instants( $s, $o );
			$html .= ' ' . \RoosterLMS\Events\CalendarLinks::menu(
				array(
					'title'    => $title,
					'start'    => null === $when ? null : $when[0],
					'end'      => null === $when ? null : $when[1],
					'page'     => $page,
					'location' => Delivery::ONLINE === $s->delivery ? __( 'Online', 'rooster-lms' ) : self::place( $s ),
					'zone'     => $s->timezone,
					'ics'      => LiveData::ics_url( $s ),
				),
				'sm' === $size ? 'sm' : '',
				true
			);
		}
		return $html;
	}

	private static function opens_text( Session $s ): string {
		return $s->join_before_min > 0
			? sprintf(
				/* translators: %d: minutes. */
				_n( 'The room opens %d minute before the start.', 'The room opens %d minutes before the start.', $s->join_before_min, 'rooster-lms' ),
				$s->join_before_min
			)
			: __( 'The room opens at the start.', 'rooster-lms' );
	}

	private static function place( Session $s ): string {
		$venue = self::venue( $s );
		return implode( ', ', array_filter( array( $venue['name'], $venue['address'] ) ) );
	}

	private static function say(): string {
		return '<span class="screen-reader-text" aria-live="polite" data-rl-live-say></span>';
	}

	private static function weekday( string $code ): string {
		global $wp_locale;
		$index = array_search( $code, Rrule::WEEKDAYS, true );
		$index = false === $index ? 0 : ( (int) $index + 1 ) % 7;
		return $wp_locale instanceof \WP_Locale ? (string) $wp_locale->get_weekday( $index ) : $code;
	}

	private static function ordinal( int $n ): string {
		switch ( $n ) {
			case 1:
				return __( 'the first', 'rooster-lms' );
			case 2:
				return __( 'the second', 'rooster-lms' );
			case 3:
				return __( 'the third', 'rooster-lms' );
			case 4:
				return __( 'the fourth', 'rooster-lms' );
			default:
				return __( 'the last', 'rooster-lms' );
		}
	}

	private static function zone( string $tz ): \DateTimeZone {
		return new \DateTimeZone( Schedule::is_zone( $tz ) ? $tz : 'UTC' );
	}
}
