<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Live\ERoom\ERoom;
use RoosterLMS\Live\LiveSettings;
use RoosterLMS\Live\Rrule;
use RoosterLMS\Live\RruleError;
use RoosterLMS\Live\Schedule;

defined( 'ABSPATH' ) || exit;

final class Reader {

	public const ZOOM_DAYS = array(
		1 => 'SU',
		2 => 'MO',
		3 => 'TU',
		4 => 'WE',
		5 => 'TH',
		6 => 'FR',
		7 => 'SA',
	);

	private const ZOOM_FREQ = array(
		1 => Rrule::DAILY,
		2 => Rrule::WEEKLY,
		3 => Rrule::MONTHLY,
	);

	public const OPTION_META = array(
		'waiting_room'      => 'stm_waiting_room',
		'join_before_host'  => 'stm_join_before_host',
		'host_video'        => 'stm_host_join_start',
		'participant_video' => 'stm_start_after_participants',
		'mute_upon_entry'   => 'stm_mute_participants',
		'enforce_login'     => 'stm_enforce_login',
	);

	public const REMOTE_META = array( 'google_meet_id', 'google_meet_link', 'microsoft_teams_id', 'microsoft_teams_link' );

	public static function read( int $post_id ): ?Meeting {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$meta = array();
		foreach ( (array) get_post_meta( $post_id ) as $key => $values ) {
			if ( is_string( $key ) && ( str_starts_with( $key, 'stm_' ) || in_array( $key, self::REMOTE_META, true ) ) && is_array( $values ) && array() !== $values ) {
				$meta[ $key ] = maybe_unserialize( $values[0] );
			}
		}
		$n = self::normalise( $meta, self::site_zone() );
		return new Meeting(
			$post_id,
			(string) $post->post_type,
			(string) $post->post_status,
			wp_strip_all_tags( (string) $post->post_title ),
			$n['service'],
			$n['timezone'],
			$n['starts_local'],
			$n['starts_at'],
			$n['duration_min'],
			$n['rrule'],
			$n['password'],
			$n['meeting_id'],
			$n['join_url'],
			$n['start_url'],
			$n['occurrences'],
			$n['options'],
			$n['host'],
			$n['meet_id'],
			$n['meet_link'],
			$n['teams_id'],
			$n['teams_link'],
			$n['agenda']
		);
	}

	public static function normalise( array $meta, string $fallback_zone ): array {
		$service = is_string( $meta[ ERoom::META_SERVICE ] ?? null ) && in_array( $meta[ ERoom::META_SERVICE ], ERoom::SERVICES, true ) ? $meta[ ERoom::META_SERVICE ] : 'zoom';
		$zoom    = is_array( $meta[ ERoom::META_ZOOM_DATA ] ?? null ) ? $meta[ ERoom::META_ZOOM_DATA ] : array();
		if ( isset( $zoom['code'], $zoom['message'] ) && ! isset( $zoom['id'] ) ) {
			$zoom = array();
		}
		$tz       = self::zone_of( $meta['stm_timezone'] ?? null, self::zone_of( $zoom['timezone'] ?? null, $fallback_zone ) );
		$duration = self::duration_of( $meta['stm_duration'] ?? ( $zoom['duration'] ?? null ), 60 );
		$local    = null;
		if ( 'zoom' === $service ) {
			$utc = self::zoom_start( $zoom );
			if ( null !== $utc ) {
				$local = Schedule::local_of_utc( $utc, $tz );
			} else {
				$local = self::combine( $meta['stm_date'] ?? null, $meta['stm_time'] ?? null, $tz );
			}
		} else {
			$local = self::combine( $meta['stm_start_date'] ?? null, $meta['stm_start_time'] ?? null, $tz );
			$end   = self::combine( $meta['stm_end_date'] ?? null, $meta['stm_end_time'] ?? null, $tz );
			if ( null !== $local && null !== $end ) {
				$minutes = intdiv( Schedule::utc_of_local( $end, $tz )->getTimestamp() - Schedule::utc_of_local( $local, $tz )->getTimestamp(), 60 );
				if ( $minutes > 0 && $minutes <= 1440 ) {
					$duration = $minutes;
				}
			}
		}
		$rrule = '';
		if ( null !== $local ) {
			$rrule = isset( $zoom['recurrence'] ) && is_array( $zoom['recurrence'] ) && in_array( (int) ( $zoom['type'] ?? 0 ), array( 8, 9 ), true )
				? self::rrule_of_zoom( $zoom['recurrence'], $local )
				: self::rrule_of_meta( $meta, $local, $tz );
		}
		$occurrences = array();
		foreach ( is_array( $zoom['occurrences'] ?? null ) ? $zoom['occurrences'] : array() as $occurrence ) {
			$start = is_array( $occurrence ) ? self::zoom_time( $occurrence['start_time'] ?? null ) : null;
			if ( null !== $start && isset( $occurrence['occurrence_id'] ) && is_scalar( $occurrence['occurrence_id'] ) ) {
				$occurrences[ $start->format( 'Y-m-d H:i:s' ) ] = (string) $occurrence['occurrence_id'];
			}
		}
		$options = array();
		foreach ( self::OPTION_META as $option => $key ) {
			$options[ $option ] = self::truthy( $meta[ $key ] ?? null );
		}
		$no_fixed = in_array( (int) ( $zoom['type'] ?? 0 ), array( 3, 6 ), true ) || 'no_fixed_time' === ( $meta['stm_recurring_type'] ?? '' );
		if ( $no_fixed ) {
			$local = null;
			$rrule = '';
		}
		return array(
			'service'      => $service,
			'timezone'     => $tz,
			'starts_local' => $local,
			'starts_at'    => null === $local ? null : Schedule::utc_of_local( $local, $tz )->format( 'Y-m-d H:i:s' ),
			'duration_min' => $duration,
			'rrule'        => $rrule,
			'password'     => substr( self::text( $meta['stm_password'] ?? ( $zoom['password'] ?? '' ) ), 0, 64 ),
			'meeting_id'   => isset( $zoom['id'] ) && is_scalar( $zoom['id'] ) ? (string) $zoom['id'] : '',
			'join_url'     => self::text( $zoom['join_url'] ?? '' ),
			'start_url'    => self::text( $zoom['start_url'] ?? '' ),
			'occurrences'  => $occurrences,
			'options'      => $options,
			'host'         => self::text( $meta['stm_host'] ?? ( $zoom['host_id'] ?? '' ) ),
			'meet_id'      => substr( self::text( $meta['google_meet_id'] ?? '' ), 0, 1024 ),
			'meet_link'    => self::text( $meta['google_meet_link'] ?? '' ),
			'teams_id'     => substr( self::text( $meta['microsoft_teams_id'] ?? '' ), 0, 1024 ),
			'teams_link'   => self::text( $meta['microsoft_teams_link'] ?? '' ),
			'agenda'       => trim( wp_strip_all_tags( html_entity_decode( self::text( $meta['stm_agenda'] ?? ( $zoom['agenda'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ),
		);
	}

	public static function combine( $date, $time, string $tz ): ?string {
		$day = self::date_of( $date, $tz );
		if ( null === $day ) {
			return null;
		}
		return $day . ' ' . ( self::time_of( $time ) ?? '00:00' ) . ':00';
	}

	public static function date_of( $value, string $tz ): ?string {
		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:$|[ T])/', $value, $m ) ) {
				return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $m[1] . '-' . $m[2] . '-' . $m[3] : null;
			}
		}
		if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
			return null;
		}
		$number = (float) $value;
		if ( $number <= 0 ) {
			return null;
		}
		$seconds = (int) floor( $number >= 1e11 ? $number / 1000 : $number );
		$zone    = new \DateTimeZone( Schedule::is_zone( $tz ) ? $tz : 'UTC' );
		$local   = ( new \DateTimeImmutable( '@' . $seconds ) )->setTimezone( $zone );
		if ( '00:00:00' === $local->format( 'H:i:s' ) ) {
			return $local->format( 'Y-m-d' );
		}
		return gmdate( 'Y-m-d', $seconds + 43200 );
	}

	public static function time_of( $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}
		$text = strtolower( trim( (string) $value ) );
		if ( ! preg_match( '/^(\d{1,2})(?::(\d{2}))?(?::\d{2})?\s*(am|pm|π\.μ\.|μ\.μ\.)?$/u', $text, $m ) ) {
			return null;
		}
		$hour   = (int) $m[1];
		$minute = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 0;
		$half   = $m[3] ?? '';
		if ( '' !== $half ) {
			if ( $hour < 1 || $hour > 12 ) {
				return null;
			}
			$pm   = 'pm' === $half || 'μ.μ.' === $half;
			$hour = ( $hour % 12 ) + ( $pm ? 12 : 0 );
		} elseif ( ! isset( $m[2] ) || '' === $m[2] ) {
			return null;
		}
		return $hour > 23 || $minute > 59 ? null : sprintf( '%02d:%02d', $hour, $minute );
	}

	public static function duration_of( $value, int $default_min ): int {
		$minutes = null;
		if ( is_int( $value ) || is_float( $value ) ) {
			$minutes = (int) $value;
		} elseif ( is_string( $value ) ) {
			$text = strtolower( trim( $value ) );
			if ( preg_match( '/^\d+$/', $text ) ) {
				$minutes = (int) $text;
			} elseif ( preg_match( '/^(\d{1,2}):(\d{2})$/', $text, $m ) ) {
				$minutes = (int) $m[1] * 60 + (int) $m[2];
			} elseif ( preg_match( '/^(?:(\d+)\s*h(?:ours?|rs?)?)?\s*(?:(\d+)\s*m(?:in(?:utes?|s)?)?)?$/', $text, $m ) && '' !== $text ) {
				$minutes = (int) ( $m[1] ?? 0 ) * 60 + (int) ( $m[2] ?? 0 );
			}
		}
		return null !== $minutes && $minutes >= 1 && $minutes <= 1440 ? $minutes : $default_min;
	}

	public static function zoom_start( array $zoom ): ?\DateTimeImmutable {
		$first = null;
		foreach ( is_array( $zoom['occurrences'] ?? null ) ? $zoom['occurrences'] : array() as $occurrence ) {
			$start = is_array( $occurrence ) ? self::zoom_time( $occurrence['start_time'] ?? null ) : null;
			if ( null !== $start && ( null === $first || $start < $first ) ) {
				$first = $start;
			}
		}
		$start = self::zoom_time( $zoom['start_time'] ?? null );
		if ( null !== $first && ( null === $start || $first < $start ) ) {
			return $first;
		}
		return $start;
	}

	public static function zoom_time( $value ): ?\DateTimeImmutable {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})$/', trim( $value ) ) ) {
			return null;
		}
		try {
			return ( new \DateTimeImmutable( trim( $value ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	public static function rrule_of_zoom( array $rec, string $local ): string {
		$freq = self::ZOOM_FREQ[ (int) ( $rec['type'] ?? 0 ) ] ?? null;
		if ( null === $freq ) {
			return '';
		}
		$until = null;
		if ( isset( $rec['end_date_time'] ) ) {
			$until = self::zoom_time( $rec['end_date_time'] );
		}
		return self::build(
			$freq,
			(int) ( $rec['repeat_interval'] ?? 1 ),
			self::zoom_days( $rec['weekly_days'] ?? '' ),
			(int) ( $rec['monthly_day'] ?? 0 ),
			(int) ( $rec['monthly_week'] ?? 0 ),
			(int) ( $rec['monthly_week_day'] ?? 0 ),
			null === $until ? (int) ( $rec['end_times'] ?? 0 ) : 0,
			$until,
			$local
		);
	}

	public static function rrule_of_meta( array $meta, string $local, string $tz ): string {
		if ( ! self::truthy( $meta['stm_recurring_enabled'] ?? null ) ) {
			return '';
		}
		$type = (int) ( $meta['stm_recurring_type'] ?? 0 );
		$freq = self::ZOOM_FREQ[ $type ] ?? null;
		if ( null === $freq ) {
			return '';
		}
		$interval = (int) ( $meta[ array(
			1 => 'stm_recurring_daily_repeat_interval',
			2 => 'stm_recurring_weekly_repeat_interval',
			3 => 'stm_recurring_monthly_repeat_interval',
		)[ $type ] ] ?? 1 );
		$days     = array();
		if ( 2 === $type ) {
			$raw  = $meta['stm_recurring_weekly_days'] ?? '';
			$days = self::zoom_days( is_array( $raw ) ? implode( ',', array_map( 'strval', $raw ) ) : (string) preg_replace( '/[^0-9,]/', '', (string) $raw ) );
		}
		$month_day = 0;
		$week      = 0;
		$week_day  = 0;
		if ( 3 === $type ) {
			if ( 'by_weekdays' === ( $meta['stm_recurring_monthly_occurs'] ?? '' ) ) {
				$week     = (int) ( $meta['stm_recurring_monthly_week'] ?? 0 );
				$week_day = (int) ( $meta['stm_recurring_monthly_week_day'] ?? 0 );
			} else {
				$month_day = (int) ( $meta['stm_recurring_monthly_day'] ?? 0 );
			}
		}
		$count = 0;
		$until = null;
		$end   = $meta['stm_recurring_end_time_type'] ?? '';
		if ( 'by_occurrences' === $end ) {
			$count = (int) ( $meta['stm_recurring_end_times'] ?? 0 );
		} elseif ( 'by_date' === $end ) {
			$day = self::date_of( $meta['stm_recurring_end_date_time'] ?? null, $tz );
			if ( null !== $day ) {
				$until = Schedule::utc_of_local( $day . ' 23:59:59', $tz );
			}
		}
		return self::build( $freq, $interval, $days, $month_day, $week, $week_day, $count, $until, $local );
	}

	public static function site_zone(): string {
		return LiveSettings::site_zone();
	}

	public static function offset_zone( string $offset ): ?string {
		return LiveSettings::offset_zone( $offset );
	}

	public static function site_zone_note(): string {
		return LiveSettings::site_zone_note();
	}

	public static function zone_of( $value, string $fallback ): string {
		return is_string( $value ) && Schedule::is_zone( trim( $value ) ) ? trim( $value ) : $fallback;
	}

	private static function build( string $freq, int $interval, array $days, int $month_day, int $week, int $week_day, int $count, ?\DateTimeImmutable $until, string $local ): string {
		$interval = max( 1, min( $interval, Rrule::MAX_INTERVAL[ $freq ] ) );
		$weekdays = array();
		$mday     = null;
		$mweek    = null;
		if ( Rrule::WEEKLY === $freq ) {
			$weekdays = $days;
		} elseif ( Rrule::MONTHLY === $freq ) {
			if ( in_array( $week, array( -1, 1, 2, 3, 4 ), true ) && isset( self::ZOOM_DAYS[ $week_day ] ) ) {
				$mweek    = $week;
				$weekdays = array( self::ZOOM_DAYS[ $week_day ] );
			} else {
				$mday = $month_day >= 1 && $month_day <= 31 ? $month_day : (int) substr( $local, 8, 2 );
			}
		}
		try {
			return Rrule::create( $freq, $interval, $weekdays, $mday, $mweek, $count > 0 ? min( $count, Rrule::MAX_COUNT ) : null, $until )->build();
		} catch ( RruleError $e ) {
			return '';
		}
	}

	private static function zoom_days( $value ): array {
		$out = array();
		foreach ( explode( ',', is_scalar( $value ) ? (string) $value : '' ) as $part ) {
			$code = self::ZOOM_DAYS[ (int) trim( $part ) ] ?? null;
			if ( null !== $code && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	private static function truthy( $value ): bool {
		return true === $value || 1 === $value || ( is_string( $value ) && in_array( strtolower( trim( $value ) ), array( 'on', '1', 'true', 'yes' ), true ) );
	}

	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
