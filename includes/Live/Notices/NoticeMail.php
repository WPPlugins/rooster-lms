<?php

namespace RoosterLMS\Live\Notices;

use RoosterLMS\Account\AccountUrls;
use RoosterLMS\Blocks\LiveMarkup;
use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Live\Ics;
use RoosterLMS\Live\Lesson\Links;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class NoticeMail {

	public const SERIES_MAX = 60;

	public static function message( string $key, \WP_User $user, string $lang, array $items ): ?array {
		$parts = self::parts_of( $key, $items );
		if ( array() === $parts ) {
			return null;
		}
		$attachments = self::attachments( $key, $parts, $lang );
		$template = \RoosterLMS\Messages\NotifierBridge::template_for( \RoosterLMS\Notify\NotificationKey::from( $key ) );
		if ( null !== $template ) {
			return \RoosterLMS\Messages\NotifierBridge::live( $template, $key, $user, $lang, $parts, $attachments );
		}
		if ( 1 === count( $parts ) ) {
			$one = self::compose( $key, $user, $parts[0][0], $parts[0][1], $parts[0][2], $lang );
			return array(
				'subject'     => $one['subject'],
				'html'        => $one['html'],
				'attachments' => $attachments,
			);
		}
		return Switcher::with(
			$lang,
			static function () use ( $key, $user, $parts, $lang, $attachments ): array {
				$font    = 'font-family:Arial,Helvetica,sans-serif;';
				$first   = '' !== (string) $user->first_name ? (string) $user->first_name : (string) $user->display_name;
				$subject = match ( $key ) {
					LiveNotices::REMINDER_24H => __( 'Your live lessons tomorrow', 'rooster-lms' ),
					LiveNotices::REMINDER_1H => __( 'Your live lessons start soon', 'rooster-lms' ),
					LiveNotices::CHANGED => __( 'New times for your live lessons', 'rooster-lms' ),
					LiveNotices::CANCELLED => __( 'Live lessons cancelled', 'rooster-lms' ),
					default => __( 'Recordings available', 'rooster-lms' ),
				};
				/* translators: %s: the recipient's first name. */
				$html = '<h2 style="' . $font . 'margin:0 0 16px;font-size:20px;color:#1d2327;">' . esc_html( sprintf( __( 'Hello %s,', 'rooster-lms' ), $first ) ) . '</h2>';
				foreach ( $parts as $n => $part ) {
					$html .= ( $n > 0 ? '<hr style="border:0;border-top:1px solid #dcdcde;margin:16px 0;" />' : '' ) . self::part( $key, $user, $part[0], $part[1], $part[2], $lang )['html'];
				}
				$html .= self::footer();
				return array(
					'subject'     => $subject,
					'html'        => Services::branded_renderer()->render( 0, $lang, $subject, $html ),
					'attachments' => $attachments,
				);
			}
		);
	}

	public static function parts_of( string $key, array $items ): array {
		$repo  = Services::live_session_repo();
		$parts = array();
		foreach ( $items as $raw ) {
			$item = LiveNotices::clean_item( $raw );
			$o    = null === $item ? null : $repo->occurrence( $item['o'] );
			$s    = null === $o ? null : $repo->get( $o->session_id );
			if ( null !== $s ) {
				$parts[] = array( $s, $o, self::payload( $key, $item, $o ) );
			}
		}
		return $parts;
	}

	public static function attachments( string $key, array $parts, string $lang ): array {
		$attachments = array();
		if ( ! in_array( $key, array( LiveNotices::CHANGED, LiveNotices::CANCELLED ), true ) ) {
			return $attachments;
		}
		$several = count( $parts ) > 1;
		foreach ( $parts as $n => $part ) {
			$title = Services::live_session_repo()->title( $part[0], $lang );
			$name  = $several ? 'lesson-' . ( $n + 1 ) . '.ics' : 'lesson.ics';

			$attachments[ $name ] = self::ics( $key, $part[0], $part[1], $part[2], $title );
		}
		return $attachments;
	}

	public static function details( string $key, \WP_User $user, Session $s, Occurrence $o, array $payload, string $lang ): string {
		return self::part( $key, $user, $s, $o, $payload, $lang, false )['html'];
	}

	public static function subject( string $key, \WP_User $user, Session $s, Occurrence $o, array $payload, string $lang ): string {
		return self::part( $key, $user, $s, $o, $payload, $lang )['subject'];
	}

	private static function payload( string $key, array $item, Occurrence $o ): array {
		if ( LiveNotices::CHANGED !== $key ) {
			return array();
		}
		$out = array(
			'old_start' => (string) $item['old_start'],
			'old_end'   => (string) $item['old_end'],
			'new_start' => $o->starts_at,
			'new_end'   => $o->ends_at,
		);
		if ( isset( $item['series'] ) ) {
			$out['series'] = $item['series'];
		}
		return $out;
	}

	public static function series_pairs( Session $s, Occurrence $o, array $payload ): array {
		$series = LiveNotices::clean_series( $payload['series'] ?? null );
		if ( null === $series || '' === $s->rrule || '' === (string) ( $payload['old_start'] ?? '' ) ) {
			return array();
		}
		$utc  = new \DateTimeZone( 'UTC' );
		$from = new \DateTimeImmutable( (string) $payload['old_start'], $utc );
		try {
			$old = Schedule::occurrences( $series['l'], $series['z'], $series['d'], $series['r'], $from, $from->modify( '+' . Schedule::HORIZON_MONTHS . ' months' ), self::SERIES_MAX );
		} catch ( \InvalidArgumentException $e ) {
			return array();
		}
		$old  = array_values( array_filter( $old, static fn( array $x ): bool => $x['start'] >= $from ) );
		$new  = Services::live_session_repo()->occurrences( $s->id, $o->start(), $o->start()->modify( '+' . Schedule::HORIZON_MONTHS . ' months' ), self::SERIES_MAX );
		$new  = array_values( array_filter( $new, static fn( Occurrence $x ): bool => $x->starts_at >= $o->starts_at ) );
		$out  = array();
		$size = min( count( $old ), count( $new ) );
		for ( $k = 0; $k < $size; $k++ ) {
			$out[] = array( $old[ $k ]['start']->format( 'Y-m-d H:i:s' ), $new[ $k ] );
		}
		return $out;
	}

	public static function compose( string $key, \WP_User $user, Session $s, Occurrence $o, array $payload, string $lang ): array {
		return Switcher::with(
			$lang,
			static function () use ( $key, $user, $s, $o, $payload, $lang ): array {
				$part  = self::part( $key, $user, $s, $o, $payload, $lang );
				$font  = 'font-family:Arial,Helvetica,sans-serif;';
				$first = '' !== (string) $user->first_name ? (string) $user->first_name : (string) $user->display_name;
				/* translators: %s: the recipient's first name. */
				$html = '<h2 style="' . $font . 'margin:0 0 16px;font-size:20px;color:#1d2327;">' . esc_html( sprintf( __( 'Hello %s,', 'rooster-lms' ), $first ) ) . '</h2>' . $part['html'] . self::footer();
				return array(
					'subject' => $part['subject'],
					'html'    => Services::branded_renderer()->render( 0, $lang, $part['subject'], $html ),
					'title'   => $part['title'],
				);
			}
		);
	}

	private static function footer(): string {
		$font   = 'font-family:Arial,Helvetica,sans-serif;';
		$footer = __( 'You receive this because you take part in this lesson. You can switch these e-mails off in your account settings.', 'rooster-lms' );
		return '<p style="' . $font . 'margin:20px 0 0;font-size:12px;color:#646970;">' . esc_html( $footer ) . ( AccountUrls::has_page() ? ' <a href="' . esc_url( AccountUrls::url( 'settings', 'learner' ) ) . '">' . esc_html__( 'Account settings', 'rooster-lms' ) . '</a>' : '' ) . '</p>';
	}

	private static function part( string $key, \WP_User $user, Session $s, Occurrence $o, array $payload, string $lang, bool $text_line = true ): array {
		$title = Services::live_session_repo()->title( $s, $lang );
		$when  = LiveMarkup::when( $s, $o->start() );
		$font  = 'font-family:Arial,Helvetica,sans-serif;';
		$join  = false;
		switch ( $key ) {
			case LiveNotices::REMINDER_24H:
				/* translators: %s: live lesson title. */
				$subject = sprintf( __( 'Tomorrow: %s', 'rooster-lms' ), $title );
				/* translators: 1: live lesson title, 2: date and time with the city of its time zone. */
				$text = sprintf( __( 'Your live lesson %1$s starts on %2$s.', 'rooster-lms' ), $title, $when );
				$join = true;
				break;
			case LiveNotices::REMINDER_1H:
				/* translators: %s: live lesson title. */
				$subject = sprintf( __( 'Starting soon: %s', 'rooster-lms' ), $title );
				/* translators: 1: live lesson title, 2: date and time with the city of its time zone. */
				$text = sprintf( __( 'Your live lesson %1$s starts in one hour (%2$s).', 'rooster-lms' ), $title, $when );
				$join = true;
				break;
			case LiveNotices::CHANGED:
				$old = '' !== (string) ( $payload['old_start'] ?? '' ) ? LiveMarkup::when( $s, new \DateTimeImmutable( (string) $payload['old_start'], new \DateTimeZone( 'UTC' ) ) ) : '';
				/* translators: %s: live lesson title. */
				$subject = sprintf( __( 'New time: %s', 'rooster-lms' ), $title );
				$dates   = count( self::series_pairs( $s, $o, $payload ) );
				if ( $dates > 1 && '' !== $old ) {
					/* translators: %s: live lesson title. */
					$subject = sprintf( __( 'New times: %s', 'rooster-lms' ), $title );
					$text    = sprintf(
						/* translators: 1: live lesson title, 2: number of upcoming dates, 3: the old date and time of the next lesson, 4: its new date and time. */
						_n(
							'The live lessons of %1$s have moved to a new time: the %2$d upcoming date moves, the next one from %3$s to %4$s. The calendar file attached updates it in your calendar.',
							'The live lessons of %1$s have moved to a new time: all %2$d upcoming dates move the same way, the next one from %3$s to %4$s. The calendar file attached updates all of them in your calendar.',
							$dates,
							'rooster-lms'
						),
						$title,
						$dates,
						$old,
						$when
					);
					$join = true;
					break;
				}
				$text = '' !== $old
					/* translators: 1: live lesson title, 2: the old date and time, 3: the new date and time. */
					? sprintf( __( 'The live lesson %1$s has moved from %2$s to %3$s. The calendar file attached updates your calendar.', 'rooster-lms' ), $title, $old, $when )
					/* translators: 1: live lesson title, 2: the new date and time. */
					: sprintf( __( 'The live lesson %1$s is now on %2$s.', 'rooster-lms' ), $title, $when );
				$join = true;
				break;
			case LiveNotices::CANCELLED:
				/* translators: %s: live lesson title. */
				$subject = sprintf( __( 'Cancelled: %s', 'rooster-lms' ), $title );
				/* translators: 1: live lesson title, 2: date and time. */
				$text = sprintf( __( 'The live lesson %1$s on %2$s has been cancelled.', 'rooster-lms' ), $title, $when );
				break;
			default:
				/* translators: %s: live lesson title. */
				$subject = sprintf( __( 'Recording available: %s', 'rooster-lms' ), $title );
				/* translators: %s: live lesson title. */
				$text = sprintf( __( 'The recording of the live lesson %s is ready to watch.', 'rooster-lms' ), $title );
		}
		$button = static fn( string $label, string $url ): string => '<p style="margin:16px 0;"><a href="' . esc_url( $url ) . '" style="' . $font . 'display:inline-block;padding:10px 18px;background:#2a69b8;color:#ffffff;text-decoration:none;border-radius:6px;font-size:15px;">' . esc_html( $label ) . '</a></p>';
		$html   = $text_line ? '<p style="' . $font . 'margin:0 0 12px;font-size:15px;line-height:1.5;color:#3c434a;">' . esc_html( $text ) . '</p>' : '';
		$venue  = self::venue( $s );
		if ( '' !== $venue && LiveNotices::RECORDING !== $key ) {
			/* translators: %s: venue name and address. */
			$html .= '<p style="' . $font . 'margin:0 0 12px;font-size:14px;color:#3c434a;">' . esc_html( sprintf( __( 'Where: %s', 'rooster-lms' ), $venue ) ) . '</p>';
		}
		if ( $join && ! in_array( $s->provider, array( ProviderKey::IN_PERSON, ProviderKey::STREAM ), true ) ) {
			$html .= $button( __( 'Join the lesson', 'rooster-lms' ), Links::personal_join( (int) $user->ID, $s->id ) );
		}
		$page = Links::session( $s );
		if ( '' !== $page && LiveNotices::CANCELLED !== $key ) {
			$html .= $button( LiveNotices::RECORDING === $key ? __( 'Watch the recording', 'rooster-lms' ) : __( 'Open the lesson', 'rooster-lms' ), $page );
		}
		return array(
			'subject' => $subject,
			'html'    => $html,
			'title'   => $title,
		);
	}

	public static function ics( string $key, Session $s, Occurrence $o, array $payload, string $title ): string {
		$host  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$old   = LiveNotices::CHANGED === $key && '' !== (string) ( $payload['old_start'] ?? '' ) ? new Occurrence( 0, $s->id, (string) $payload['old_start'], (string) ( $payload['old_end'] ?? $payload['old_start'] ), '', Occurrence::SCHEDULED ) : $o;
		$stamp = Clock::timestamp();
		$sequence = max( 1, intdiv( $stamp - 1577836800, 60 ) );
		$pairs = LiveNotices::CHANGED === $key ? self::series_pairs( $s, $o, $payload ) : array();
		if ( array() === $pairs ) {
			$pairs = array( array( $old->starts_at, $o ) );
		}
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:' . Ics::PRODID,
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
		);
		foreach ( $pairs as $pair ) {
			$now       = $pair[1];
			$was       = new Occurrence( 0, $s->id, $pair[0], $pair[0], '', Occurrence::SCHEDULED );
			$cancelled = LiveNotices::CANCELLED === $key || $now->is_cancelled();
			$lines     = array_merge(
				$lines,
				array(
					'BEGIN:VEVENT',
					'UID:' . Ics::uid( $s, $was, $host ),
					'SEQUENCE:' . $sequence,
					'DTSTAMP:' . gmdate( 'Ymd\THis\Z', $stamp ),
					'DTSTART:' . Ics::utc( $now->starts_at ),
					'DTEND:' . Ics::utc( $now->ends_at ),
					'SUMMARY:' . Ics::text( $title ),
					'URL:' . Ics::uri( Links::session( $s ) ),
					'STATUS:' . ( $cancelled ? 'CANCELLED' : 'CONFIRMED' ),
					'END:VEVENT',
				)
			);
		}
		$lines[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( Ics::class, 'fold' ), $lines ) ) . "\r\n";
	}

	private static function venue( Session $s ): string {
		$venue_id = $s->venue_id;
		if ( $venue_id <= 0 && $s->course_id > 0 && \RoosterLMS\Content\Delivery::ONLINE !== $s->delivery ) {
			$venue_id = (int) ( Services::course_repo()->get( $s->course_id )?->venue_id ?? 0 );
		}
		$venue = $venue_id > 0 ? Services::venue_repo()->get( $venue_id ) : null;
		if ( null === $venue ) {
			return '';
		}
		$name = (string) ( Services::venue_repo()->names( array( $venue->id ), Switcher::current() )[ $venue->id ]['name'] ?? $venue->name );
		return implode( ', ', array_filter( array( $name, $venue->address, $venue->city ) ) );
	}
}
