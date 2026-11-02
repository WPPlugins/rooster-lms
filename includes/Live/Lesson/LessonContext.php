<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Blocks\LiveData;
use RoosterLMS\Domain\Services;
use RoosterLMS\Live\Occurrence;
use RoosterLMS\Live\Phase;
use RoosterLMS\Live\PhaseService;
use RoosterLMS\Live\Session;
use RoosterLMS\Live\SessionState;

defined( 'ABSPATH' ) || exit;

final class LessonContext {

	public function __construct(
		public readonly int $unit_id,
		public readonly int $course_id,
		public readonly array $sessions,
		public readonly ?Session $session,
		public readonly ?Occurrence $occurrence,
		public readonly Phase $phase,
		public readonly ?Occurrence $earlier = null
	) {}

	public static function for_unit( int $unit_id, int $course_id = 0, ?\DateTimeImmutable $now = null ): ?self {
		$now = $now ?? PhaseService::now();
		$sessions = array_values( array_filter( LiveData::for_units( array( $unit_id ) )[ $unit_id ] ?? array(), static fn( Session $s ): bool => SessionState::TRASHED !== $s->state ) );
		if ( array() === $sessions ) {
			return null;
		}
		$by_id = array();
		foreach ( $sessions as $session ) {
			$by_id[ $session->id ] = $session;
		}
		$active = array_keys( array_filter( $by_id, static fn( Session $s ): bool => $s->is_active() && $s->is_scheduled() ) );
		$next   = array() === $active ? array() : LiveData::next_occurrences( array_map( static fn( int $id ): Session => $by_id[ $id ], $active ) );
		$last   = array() === $active ? array() : Services::live_session_repo()->last_occurrences( $active, $now );
		$phases = Services::live_phases();

		$candidates = array();
		foreach ( array_merge( array_values( $last ), array_values( $next ) ) as $o ) {
			if ( $o instanceof Occurrence && ! $o->is_cancelled() && isset( $by_id[ $o->session_id ] ) ) {
				$candidates[ $o->id ] = array( $o, $phases->phase( $o, $by_id[ $o->session_id ], $now ) );
			}
		}
		$pick = null;
		foreach ( $candidates as $c ) {
			if ( Phase::LIVE === $c[1] && ( null === $pick || $c[0]->starts_at > $pick[0]->starts_at ) ) {
				$pick = $c;
			}
		}
		if ( null === $pick ) {
			foreach ( $candidates as $c ) {
				if ( Phase::SCHEDULED === $c[1] && ( null === $pick || $c[0]->starts_at < $pick[0]->starts_at ) ) {
					$pick = $c;
				}
			}
		}
		$earlier = null;
		foreach ( $candidates as $c ) {
			if ( in_array( $c[1], array( Phase::ENDED, Phase::RECORDED ), true ) && ( null === $earlier || $c[0]->starts_at > $earlier[0]->starts_at ) ) {
				$earlier = $c;
			}
		}
		if ( null === $pick ) {
			$pick    = $earlier;
			$earlier = null;
		}
		$keep = null !== $earlier && Phase::RECORDED === $earlier[1] ? $earlier[0] : null;
		if ( null === $pick ) {
			$first = $sessions[0];
			foreach ( $sessions as $session ) {
				if ( $session->is_active() ) {
					$first = $session;
					break;
				}
			}
			return new self( $unit_id, $course_id > 0 ? $course_id : $first->course_id, $sessions, $first, null, $first->is_active() ? Phase::SCHEDULED : Phase::ENDED );
		}
		$session = $by_id[ $pick[0]->session_id ];
		return new self( $unit_id, $course_id > 0 ? $course_id : $session->course_id, $sessions, $session, $pick[0], $pick[1], $keep );
	}
}
