<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class CourseCompletion extends Report {

	public static function name(): string {
		return 'course-completion';
	}

	public static function label(): string {
		return __( 'Completion rate per course', 'rooster-lms' );
	}

	public static function description(): string {
		return 'Completion per course for the learners who enrolled in a period (default all time): enrolled, not started, in progress, completed, the completion rate (%) and the average and longest number of days from enrolment to completion. Answers "what is the completion rate per course", "how long does a learner take to finish each course", "which courses have no enrolments". Filter by course_id / course and org_id. For where learners stop inside a course call rooster_lms_drop_points.';
	}

	public static function all_time_by_default(): bool {
		return true;
	}

	public static function properties(): array {
		return array_merge(
			array(
				'order_by' => array(
					'type'        => 'string',
					'enum'        => array( 'enrolled', 'completion_rate', 'completed', 'days' ),
					'description' => 'Sort order (default enrolled, most first).',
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
		$limit = $this->limit( $input );
		$from  = SqlPart::of( 'FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle', Db::table( 'enrolments' ), Db::table( 'progress' ) );
		$where = SqlPart::of( ' WHERE e.status = 1' )->add( self::between( 'e.enrolled_at', $period ) )->add( SqlPart::and_in( 'e.course_id', $courses ) );
		if ( $org > 0 ) {
			$where = $where->add( ' AND EXISTS (SELECT 1 FROM %i g WHERE g.user_id = e.user_id AND g.course_id = e.course_id AND g.org_id = %d AND g.revoked_at IS NULL)', Db::table( 'grants' ), $org );
		}
		$order = match ( (string) ( $input['order_by'] ?? 'enrolled' ) ) {
			'completion_rate' => ' ORDER BY (SUM(p.status = 2) / COUNT(*)) DESC, enrolled DESC',
			'completed'       => ' ORDER BY completed DESC, enrolled DESC',
			'days'            => ' ORDER BY avg_days DESC',
			default           => ' ORDER BY enrolled DESC, completed DESC',
		};
		$rows   = Db::rows(
			SqlPart::of(
				'SELECT e.course_id, COUNT(*) AS enrolled, SUM(p.status = 0) AS not_started, SUM(p.status = 1) AS in_progress, SUM(p.status = 2) AS completed, '
				. 'AVG(CASE WHEN p.status = 2 AND p.completed_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, e.enrolled_at, p.completed_at) / 24 END) AS avg_days, '
				. 'MAX(CASE WHEN p.status = 2 AND p.completed_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, e.enrolled_at, p.completed_at) / 24 END) AS max_days, '
				. 'AVG(CASE WHEN p.status = 2 THEN p.score END) AS avg_score '
			)->add( $from )->add( $where )->add( ' GROUP BY e.course_id' . $order . ' LIMIT %d', $limit )
		);
		$titles = $this->course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$out    = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'course_id'       => (int) $r['course_id'],
				'course'          => $titles[ (int) $r['course_id'] ] ?? '',
				'enrolled'        => (int) $r['enrolled'],
				'not_started'     => (int) $r['not_started'],
				'in_progress'     => (int) $r['in_progress'],
				'completed'       => (int) $r['completed'],
				'completion_rate' => self::pct( (int) $r['completed'], (int) $r['enrolled'] ),
				'avg_days'        => null === $r['avg_days'] ? null : round( (float) $r['avg_days'], 1 ),
				'max_days'        => null === $r['max_days'] ? null : round( (float) $r['max_days'], 1 ),
				'avg_score'       => null === $r['avg_score'] ? null : round( (float) $r['avg_score'], 1 ),
			);
		}
		$without = array();
		if ( array() === $courses && $period['all'] && 0 === $org ) {
			$ids     = array_map( 'intval', Db::col( 'SELECT c.id FROM %i c WHERE c.state = 1 AND NOT EXISTS (SELECT 1 FROM %i e WHERE e.course_id = c.id) ORDER BY c.id LIMIT %d', Db::table( 'courses' ), Db::table( 'enrolments' ), $limit ) );
			$wtitles = $this->course_titles( $ids );
			foreach ( $ids as $id ) {
				$without[] = array(
					'course_id' => $id,
					'course'    => $wtitles[ $id ] ?? '',
				);
			}
		}
		return $this->head( $period ) + array(
			'rows'                       => $out,
			'courses_without_enrolments' => $without,
			'note'                       => 'The period selects the learners by their enrolment date; the state is today\'s. completion_rate is completed / enrolled in %; avg_days counts from enrolment to completion.',
		);
	}
}
