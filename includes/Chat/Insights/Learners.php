<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class Learners extends Report {

	public static function name(): string {
		return 'learners';
	}

	public static function label(): string {
		return __( 'Learners by state', 'rooster-lms' );
	}

	public static function description(): string {
		return 'Learners (pseudonymised as Learner #N) with an enrolment in a given state: status not_started / in_progress / completed, inactive_days N (no activity for N days with the course unfinished), expiring_days N (access ends within N days), failed_attempts N (at least N failed graded quiz attempts in the course), behind_cohort (the cohort ended or ends within 14 days and the course is unfinished); any combination, with course_id / course, org_id and the period of enrolment. Answers "who enrolled but never started", "who has been inactive for 30 days", "who is about to lose access", "who failed an exam twice", "who is behind their cohort". For one learner\'s record call rooster_lms_learner.';
	}

	public static function all_time_by_default(): bool {
		return true;
	}

	public static function properties(): array {
		return array_merge(
			array(
				'status'          => array(
					'type'        => 'string',
					'enum'        => array( 'not_started', 'in_progress', 'completed' ),
					'description' => 'The state of the enrolment today.',
				),
				'inactive_days'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'Only learners with no activity for this many days and the course unfinished.',
				),
				'expiring_days'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'Only learners whose access to the course ends within this many days.',
				),
				'failed_attempts' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'Only learners with at least this many failed graded quiz attempts in the course.',
				),
				'behind_cohort'   => array(
					'type'        => 'boolean',
					'description' => 'Only learners of a cohort whose class period ended or ends within 14 days with the course unfinished.',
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
		$limit   = $this->limit( $input );
		$filters = array();
		$from    = SqlPart::of(
			'FROM %i e JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle LEFT JOIN %i g ON g.id = (SELECT MAX(g2.id) FROM %i g2 WHERE g2.user_id = e.user_id AND g2.course_id = e.course_id AND g2.revoked_at IS NULL)',
			Db::table( 'enrolments' ),
			Db::table( 'progress' ),
			Db::table( 'grants' ),
			Db::table( 'grants' )
		);
		$where   = SqlPart::of( ' WHERE e.status = 1' )->add( self::between( 'e.enrolled_at', $period ) )->add( SqlPart::and_in( 'e.course_id', $courses ) );
		if ( $org > 0 ) {
			$where = $where->add( ' AND g.org_id = %d', $org );
		}
		$statuses = array(
			'not_started' => ProgressStatus::NOT_STARTED,
			'in_progress' => ProgressStatus::IN_PROGRESS,
			'completed'   => ProgressStatus::COMPLETED,
		);
		$status   = $statuses[ (string) ( $input['status'] ?? '' ) ] ?? null;
		if ( null !== $status ) {
			$where     = $where->add( ' AND p.status = %d', $status->value );
			$filters[] = 'status ' . $input['status'];
		}
		$inactive = (int) ( $input['inactive_days'] ?? 0 );
		if ( $inactive > 0 ) {
			$where     = $where->add( ' AND p.status <> 2 AND COALESCE(p.last_activity_at, e.enrolled_at) < %s', self::days_from_now( -$inactive ) );
			$filters[] = 'inactive for ' . $inactive . ' days';
		}
		$expiring = (int) ( $input['expiring_days'] ?? 0 );
		if ( $expiring > 0 ) {
			$where     = $where->add( ' AND e.access_until IS NOT NULL AND e.access_until BETWEEN %s AND %s', self::now(), self::days_from_now( $expiring ) );
			$filters[] = 'access ends within ' . $expiring . ' days';
		}
		$failed = (int) ( $input['failed_attempts'] ?? 0 );
		if ( $failed > 0 ) {
			$where     = $where->add( ' AND (SELECT COUNT(*) FROM %i a WHERE a.user_id = e.user_id AND a.course_id = e.course_id AND a.cycle = e.cycle AND a.mode = 1 AND a.result = 2 AND a.status IN (2, 3, 4)) >= %d', Db::table( 'attempts' ), $failed );
			$filters[] = 'at least ' . $failed . ' failed quiz attempts';
		}
		if ( ! empty( $input['behind_cohort'] ) ) {
			$where     = $where->add( ' AND p.status <> 2 AND g.cohort_id > 0 AND EXISTS (SELECT 1 FROM %i c WHERE c.id = g.cohort_id AND c.state = 1 AND c.ends_at < %s)', Db::table( 'cohorts' ), self::days_from_now( 14 ) );
			$filters[] = 'behind the cohort\'s class period';
		}
		$order = $inactive > 0 ? ' ORDER BY COALESCE(p.last_activity_at, e.enrolled_at) ASC' : ( $expiring > 0 ? ' ORDER BY e.access_until ASC' : ' ORDER BY e.enrolled_at DESC' );
		$rows  = Db::rows(
			SqlPart::of( 'SELECT e.user_id, e.course_id, e.enrolled_at, e.access_until, p.status, p.percent, p.items_done, p.items_total, p.last_activity_at, p.completed_at, COALESCE(g.org_id, 0) AS org_id, COALESCE(g.cohort_id, 0) AS cohort_id' )
				->add( $failed > 0 ? SqlPart::of( ', (SELECT COUNT(*) FROM %i a WHERE a.user_id = e.user_id AND a.course_id = e.course_id AND a.cycle = e.cycle AND a.mode = 1 AND a.result = 2 AND a.status IN (2, 3, 4)) AS failed_attempts', Db::table( 'attempts' ) ) : new SqlPart() )
				->add( ' ' )->add( $from )->add( $where )->add( $order . ' LIMIT %d', $limit )
		);
		$total = (int) Db::value( SqlPart::of( 'SELECT COUNT(*) ' )->add( $from )->add( $where ) );

		$titles = $this->course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$orgs   = $this->org_names( array_map( static fn( array $r ): int => (int) $r['org_id'], $rows ) );
		$out    = array();
		foreach ( $rows as $r ) {
			$row = array(
				'learner'          => self::learner( (int) $r['user_id'] ),
				'learner_id'       => (int) $r['user_id'],
				'course_id'        => (int) $r['course_id'],
				'course'           => $titles[ (int) $r['course_id'] ] ?? '',
				'organisation'     => $orgs[ (int) $r['org_id'] ] ?? '',
				'status'           => strtolower( ( ProgressStatus::tryFrom( (int) $r['status'] ) ?? ProgressStatus::NOT_STARTED )->name ),
				'percent'          => (int) $r['percent'],
				'lessons_done'     => (int) $r['items_done'] . '/' . (int) $r['items_total'],
				'enrolled_at'      => self::local( $r['enrolled_at'] ),
				'last_activity_at' => self::local( $r['last_activity_at'] ),
				'completed_at'     => self::local( $r['completed_at'] ),
				'access_until'     => self::local( $r['access_until'] ),
			);
			if ( (int) $r['cohort_id'] > 0 ) {
				$row['cohort_id'] = (int) $r['cohort_id'];
			}
			if ( isset( $r['failed_attempts'] ) ) {
				$row['failed_attempts'] = (int) $r['failed_attempts'];
			}
			$out[] = $row;
		}
		return $this->head( $period ) + array(
			'filters' => $filters,
			'total'   => $total,
			'shown'   => count( $out ),
			'rows'    => $out,
			'note'    => 'Learners are pseudonymised: refer to them as Learner #N. Dates are the site\'s local time.',
		);
	}
}
