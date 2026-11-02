<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Attendance\AttendanceStatus;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

final class LiveSessions extends Report {

	public static function name(): string {
		return 'live-sessions';
	}

	public static function label(): string {
		return __( 'Live sessions and attendance', 'rooster-lms' );
	}

	public static function description(): string {
		return 'Live sessions (online or in person) whose dates fall in a period, each date with its course, start, capacity, learners registered, present, late, absent, excused, no-shows and empty seats; attendance rate per session. With occurrence_id (from a row) the roster of that date: who registered and whether they attended, pseudonymised. Answers "attendance per session this month", "which sessions had empty seats", "who registered and did not attend". Filter by course_id / course.';
	}

	public static function properties(): array {
		return array_merge(
			array(
				'occurrence_id' => array(
					'type'        => 'integer',
					'description' => 'One date of a session (the occurrence_id of a row): its roster.',
				),
				'upcoming'      => array(
					'type'        => 'boolean',
					'description' => 'The dates ahead (from today on) instead of the period.',
				),
			),
			self::course_properties()
		);
	}

	public function run( array $input ): array {
		$period  = $this->period( $input );
		$courses = $this->course_ids( $input );
		if ( null === $courses ) {
			return $this->not_found( 'course' );
		}
		$limit      = $this->limit( $input );
		$occurrence = (int) ( $input['occurrence_id'] ?? 0 );
		if ( $occurrence > 0 ) {
			return $this->head( $period ) + $this->roster( $occurrence );
		}
		$now   = self::now();
		$where = SqlPart::of( ' WHERE s.state = 1 AND o.state = 1' )->add( SqlPart::and_in( 's.course_id', $courses ) );
		if ( ! empty( $input['upcoming'] ) ) {
			$where = $where->add( ' AND o.starts_at >= %s', $now );
			$order = ' ORDER BY o.starts_at ASC';
		} else {
			$where = $where->add( self::between( 'o.starts_at', $period ) );
			$order = ' ORDER BY o.starts_at DESC';
		}
		$rows = Db::rows(
			SqlPart::of( 'SELECT o.id, o.session_id, o.starts_at, o.ends_at, s.course_id, s.capacity, s.delivery, s.unit_id FROM %i o JOIN %i s ON s.id = o.session_id', Db::table( 'live_occurrences' ), Db::table( 'live_sessions' ) )
				->add( $where )
				->add( $order . ' LIMIT %d', $limit )
		);
		if ( array() === $rows ) {
			return $this->head( $period ) + array(
				'rows' => array(),
				'note' => 'No live session dates in this period.',
			);
		}
		$ids   = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$marks = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT occurrence_id, SUM(status = 1) AS present, SUM(status = 2) AS late, SUM(status = 3) AS absent, SUM(status = 4) AS excused, COUNT(*) AS marked FROM %i WHERE 1 = 1', Db::table( 'attendance' ) )->add( SqlPart::and_in( 'occurrence_id', $ids ) )->add( ' GROUP BY occurrence_id' ) ) as $m ) {
			$marks[ (int) $m['occurrence_id'] ] = $m;
		}
		$course_ids = array_values( array_unique( array_filter( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) ) ) );
		$registered = array();
		if ( array() !== $course_ids ) {
			foreach ( Db::rows( SqlPart::of( 'SELECT course_id, COUNT(*) AS n FROM %i WHERE status = 1', Db::table( 'enrolments' ) )->add( SqlPart::and_in( 'course_id', $course_ids ) )->add( ' GROUP BY course_id' ) ) as $r ) {
				$registered[ (int) $r['course_id'] ] = (int) $r['n'];
			}
		}
		$sessions = Services::live_session_repo()->get_many( array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['session_id'], $rows ) ) ) );
		$titles   = Services::live_session_repo()->titles( array_values( $sessions ), Names::display_language() );
		$ctitles  = $this->course_titles( $course_ids );
		$out      = array();
		foreach ( $rows as $r ) {
			$id       = (int) $r['id'];
			$m        = $marks[ $id ] ?? array();
			$present  = (int) ( $m['present'] ?? 0 ) + (int) ( $m['late'] ?? 0 );
			$course   = (int) $r['course_id'];
			$reg      = $course > 0 ? ( $registered[ $course ] ?? 0 ) : null;
			$past     = $r['ends_at'] < $now;
			$capacity = (int) $r['capacity'];
			$out[]    = array(
				'occurrence_id'   => $id,
				'session_id'      => (int) $r['session_id'],
				'session'         => $titles[ (int) $r['session_id'] ] ?? '',
				'course_id'       => $course,
				'course'          => $ctitles[ $course ] ?? '',
				'delivery'        => match ( (int) $r['delivery'] ) {
					3       => 'in_person',
					4       => 'hybrid',
					default => 'online',
				},
				'starts_at'       => self::local( $r['starts_at'] ),
				'ends_at'         => self::local( $r['ends_at'] ),
				'state'           => $past ? 'past' : 'upcoming',
				'capacity'        => $capacity > 0 ? $capacity : null,
				'registered'      => $reg,
				'present'         => $present,
				'late'            => (int) ( $m['late'] ?? 0 ),
				'absent'          => (int) ( $m['absent'] ?? 0 ),
				'excused'         => (int) ( $m['excused'] ?? 0 ),
				'no_shows'        => $past && null !== $reg ? max( 0, $reg - $present - (int) ( $m['excused'] ?? 0 ) ) : null,
				'attendance_rate' => $past && null !== $reg ? self::pct( $present, $reg ) : null,
				'empty_seats'     => $capacity > 0 ? max( 0, $capacity - ( $past ? $present : (int) $reg ) ) : null,
			);
		}
		return $this->head( $period ) + array(
			'rows' => $out,
			'note' => 'registered = the active learners of the session\'s course (a standalone event has none to count); no_shows = registered who were not marked present or excused, once the date is past. For who did not attend call again with occurrence_id.',
		);
	}

	private function roster( int $occurrence_id ): array {
		$o = Services::live_session_repo()->occurrence( $occurrence_id );
		if ( null === $o ) {
			return array( 'error' => 'No session date with this occurrence_id: call rooster_lms_live_sessions for the list.' );
		}
		$session = Services::live_session_repo()->get( $o->session_id );
		$rows    = array();
		$counts  = array(
			'present'  => 0,
			'late'     => 0,
			'absent'   => 0,
			'excused'  => 0,
			'unmarked' => 0,
		);
		foreach ( Services::attendance()->roster( $occurrence_id ) as $entry ) {
			$mark            = $entry['mark'];
			$slug            = is_array( $mark ) && ( $mark['status'] ?? null ) instanceof AttendanceStatus ? $mark['status']->slug() : 'unmarked';
			$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
			$rows[]          = array(
				'learner'    => self::learner( (int) $entry['user_id'] ),
				'learner_id' => (int) $entry['user_id'],
				'attendance' => $slug,
			);
		}
		return array(
			'occurrence_id' => $occurrence_id,
			'session'       => null === $session ? '' : ( Services::live_session_repo()->titles( array( $session ), Names::display_language() )[ $session->id ] ?? '' ),
			'starts_at'     => self::local( $o->starts_at ),
			'counts'        => $counts,
			'roster'        => $rows,
			'note'          => 'unmarked = registered and never marked (a no-show once the date is past). Learners are pseudonymised.',
		);
	}
}
