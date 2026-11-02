<?php

namespace RoosterLMS\Live\ERoom;

use RoosterLMS\Core\Clock;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ERoom\Meeting;
use RoosterLMS\Import\ERoom\Reader;
use RoosterLMS\Live\Placement;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Schedule;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class Linker {

	private static int $linking = 0;

	public static function link( int $post_id, Actor $actor ): Session {
		$meeting = Reader::read( $post_id );
		if ( null === $meeting || ! ERoom::is_type( $meeting->post_type ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$service = Services::live_sessions();
		$repo    = Services::live_session_repo();
		$repo->forget();
		$current = $repo->by_eroom_post( $post_id );
		if ( null !== $current && ! self::linked( $current ) ) {
			return $current;
		}
		$input = self::input( $meeting, $current );
		if ( 'publish' === $meeting->status ) {
			$input['state'] = 'active';
		}
		return self::quiet(
			static function () use ( $service, $current, $input, $actor ): Session {
				if ( null !== $current ) {
					return $service->update( $current->id, $input, $actor );
				}
				return $service->create( $input + array( 'placement' => Placement::STANDALONE->slug() ), $actor );
			}
		);
	}

	public static function input( Meeting $meeting, ?Session $current = null ): array {
		$local = $meeting->starts_local;
		if ( null !== $current && self::keeps_start( $current, $meeting ) ) {
			$local = $current->starts_local;
		}
		return array(
			'title'          => '' !== $meeting->title ? $meeting->title : __( 'Live session', 'rooster-lms' ),
			'provider'       => ProviderKey::EROOM->slug(),
			'timezone'       => $meeting->timezone,
			'starts_local'   => $local ?? '',
			'duration_min'   => $meeting->duration_min,
			'rrule'          => $meeting->rrule,
			'password'       => $meeting->password,
			'provider_input' => array( 'eroom_post_id' => $meeting->post_id ),
		);
	}

	public static function keeps_start( Session $current, Meeting $meeting ): bool {
		if ( '' === $current->rrule || '' === $meeting->rrule || null === $current->starts_local || null === $meeting->starts_local ) {
			return false;
		}
		if ( $current->timezone !== $meeting->timezone || substr( $current->starts_local, 11, 5 ) !== substr( $meeting->starts_local, 11, 5 ) || $meeting->starts_local <= $current->starts_local ) {
			return false;
		}
		$begun = $current->start_utc();
		if ( null === $begun || $begun->getTimestamp() > Clock::timestamp() ) {
			return false;
		}
		$start = Schedule::utc_of_local( $meeting->starts_local, $meeting->timezone );
		$found = Schedule::occurrences( $current->starts_local, $current->timezone, $current->duration_min, $meeting->rrule, $start->modify( '-1 minute' ), $start->modify( '+1 minute' ), 1 );
		return isset( $found[0] ) && $found[0]['start']->getTimestamp() === $start->getTimestamp();
	}

	public static function linked( Session $s ): bool {
		return \RoosterLMS\Live\ProviderKey::EROOM === $s->provider;
	}

	public static function quiet( callable $work ) {
		++self::$linking;
		try {
			return $work();
		} finally {
			--self::$linking;
		}
	}

	public static function linking(): bool {
		return self::$linking > 0;
	}
}
