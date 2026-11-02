<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Ics {

	public const PRODID = '-//Rooster LMS//Live sessions//EN';

	public static function calendar( Session $s, array $occurrences, string $title, string $url, string $description, int $stamp ): string {
		$host  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:' . self::PRODID,
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::text( $title ),
		);
		foreach ( $occurrences as $o ) {
			$cancelled = $o->is_cancelled() || SessionState::ACTIVE !== $s->state;
			$lines[]   = 'BEGIN:VEVENT';
			$lines[]   = 'UID:' . self::uid( $s, $o, $host );
			$lines[]   = 'DTSTAMP:' . gmdate( 'Ymd\THis\Z', $stamp );
			$lines[]   = 'DTSTART:' . self::utc( $o->starts_at );
			$lines[]   = 'DTEND:' . self::utc( $o->ends_at );
			$lines[]   = 'SUMMARY:' . self::text( $title );
			if ( '' !== $description ) {
				$lines[] = 'DESCRIPTION:' . self::text( $description );
			}
			if ( '' !== $url ) {
				$lines[] = 'URL:' . self::uri( $url );
			}
			$lines[] = 'STATUS:' . ( $cancelled ? 'CANCELLED' : 'CONFIRMED' );
			$lines[] = 'END:VEVENT';
		}
		$lines[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}

	public static function uid( Session $s, Occurrence $o, string $host ): string {
		return 'rooster-lms-live-' . $s->id . '-' . self::utc( $o->starts_at ) . '@' . ( '' !== $host ? $host : 'localhost' );
	}

	public static function uri( string $url ): string {
		return str_replace( array( "\r", "\n" ), '', $url );
	}

	public static function filename( Session $s ): string {
		return 'live-session-' . $s->id . '.ics';
	}

	public static function utc( string $utc ): string {
		return str_replace( array( '-', ':' ), '', str_replace( ' ', 'T', substr( $utc, 0, 19 ) ) ) . 'Z';
	}

	public static function text( string $value ): string {
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		return str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\\;', '\\,', '\\n' ), $value );
	}

	public static function fold( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out   = array();
		$chunk = '';
		$limit = 75;
		foreach ( preg_split( '//u', $line, -1, PREG_SPLIT_NO_EMPTY ) as $char ) {
			if ( strlen( $chunk ) + strlen( $char ) > $limit ) {
				$out[] = $chunk;
				$chunk = '';
				$limit = 74;
			}
			$chunk .= $char;
		}
		$out[] = $chunk;
		return implode( "\r\n ", $out );
	}
}
