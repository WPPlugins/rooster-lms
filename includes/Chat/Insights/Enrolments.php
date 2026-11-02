<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Enrolment\GrantSource;

defined( 'ABSPATH' ) || exit;

final class Enrolments extends Report {

	public static function name(): string {
		return 'enrolments';
	}

	public static function label(): string {
		return __( 'Enrolments by period', 'rooster-lms' );
	}

	public static function description(): string {
		return 'How many learners enrolled in a period and in which courses: enrolments grouped by course, organisation, month, week or source (manual, self, purchase, import, plan…), each group with how many have not started and how many completed. Answers "how many enrolled this month and where", "which course gained the most learners this quarter", "which organisations enrolled the most people". Filter by course_id / course and org_id.';
	}

	public static function properties(): array {
		return array_merge(
			array(
				'group_by' => array(
					'type'        => 'string',
					'enum'        => array( 'course', 'organisation', 'month', 'week', 'source' ),
					'description' => 'How to group the enrolments (default course).',
				),
			),
			self::course_properties(),
			self::org_properties()
		);
	}

	public function run( array $input ): array {
		$period  = $this->period( $input );
		$courses = $this->course_ids( $input );
		if ( null === $courses ) {
			return $this->not_found( 'course' );
		}
		$org = $this->org_id( $input );
		if ( null === $org ) {
			return $this->not_found( 'organisation' );
		}
		$group  = (string) ( $input['group_by'] ?? 'course' );
		$limit  = $this->limit( $input );
		$offset = self::offset_seconds();
		$from   = SqlPart::of( 'FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle', Db::table( 'enrolments' ), Db::table( 'progress' ) );
		$join   = new SqlPart();
		$where  = SqlPart::of( ' WHERE 1 = 1' )->add( self::between( 'e.enrolled_at', $period ) )->add( SqlPart::and_in( 'e.course_id', $courses ) );
		if ( 'organisation' === $group || 'source' === $group || $org > 0 ) {
			$join = SqlPart::of( ' LEFT JOIN %i g ON g.id = (SELECT MAX(g2.id) FROM %i g2 WHERE g2.user_id = e.user_id AND g2.course_id = e.course_id AND g2.revoked_at IS NULL)', Db::table( 'grants' ), Db::table( 'grants' ) );
			if ( $org > 0 ) {
				$where = $where->add( ' AND g.org_id = %d', $org );
			}
		}
		$key = match ( $group ) {
			'organisation' => SqlPart::of( 'COALESCE(g.org_id, 0)' ),
			'source'       => SqlPart::of( 'COALESCE(g.sources, 0)' ),
			'month'        => SqlPart::of( 'DATE_FORMAT(DATE_ADD(e.enrolled_at, INTERVAL %d SECOND), %s)', $offset, '%Y-%m' ),
			'week'         => SqlPart::of( 'DATE_FORMAT(DATE_ADD(e.enrolled_at, INTERVAL %d SECOND), %s)', $offset, '%x-W%v' ),
			default        => SqlPart::of( 'e.course_id' ),
		};
		$order = in_array( $group, array( 'month', 'week' ), true ) ? ' ORDER BY k DESC' : ' ORDER BY n DESC, k';
		$rows  = Db::rows(
			SqlPart::of( 'SELECT ' )->add( $key )->add( ' AS k, COUNT(*) AS n, SUM(p.status = 0) AS not_started, SUM(p.status = 1) AS in_progress, SUM(p.status = 2) AS completed, COUNT(DISTINCT e.user_id) AS learners ' )
				->add( $from )->add( $join )->add( $where )->add( ' GROUP BY k' . $order . ' LIMIT %d', $limit )
		);
		$total = Db::row( SqlPart::of( 'SELECT COUNT(*) AS n, COUNT(DISTINCT e.user_id) AS learners ' )->add( $from )->add( $join )->add( $where ) );

		$names = array();
		if ( 'course' === $group ) {
			$names = $this->course_titles( array_map( static fn( array $r ): int => (int) $r['k'], $rows ) );
		} elseif ( 'organisation' === $group ) {
			$names = $this->org_names( array_map( static fn( array $r ): int => (int) $r['k'], $rows ) );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$k     = $r['k'];
			$label = match ( $group ) {
				'course'       => $names[ (int) $k ] ?? ( 'Course #' . (int) $k ),
				'organisation' => $names[ (int) $k ] ?? ( 'Organisation #' . (int) $k ),
				'source'       => 0 === (int) $k ? 'unknown' : implode( '+', GrantSource::slugs( (int) $k ) ),
				default        => (string) $k,
			};
			$row = array(
				'label'       => $label,
				'enrolments'  => (int) $r['n'],
				'learners'    => (int) $r['learners'],
				'not_started' => (int) $r['not_started'],
				'in_progress' => (int) $r['in_progress'],
				'completed'   => (int) $r['completed'],
			);
			if ( 'course' === $group ) {
				$row = array( 'course_id' => (int) $k ) + $row;
			} elseif ( 'organisation' === $group ) {
				$row = array( 'org_id' => (int) $k ) + $row;
			}
			$out[] = $row;
		}
		return $this->head( $period ) + array(
			'group_by'         => $group,
			'total_enrolments' => (int) ( $total['n'] ?? 0 ),
			'total_learners'   => (int) ( $total['learners'] ?? 0 ),
			'rows'             => $out,
			'note'             => 'An enrolment is a learner\'s access to a course; not_started / in_progress / completed is the state of that enrolment today. Learners who enrolled but never started: call rooster_lms_learners with status not_started and the same period.',
		);
	}
}
