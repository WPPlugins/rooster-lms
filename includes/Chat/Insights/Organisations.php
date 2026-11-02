<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

final class Organisations extends Report {

	public static function name(): string {
		return 'organisations';
	}

	public static function label(): string {
		return __( 'Organisations and cohorts', 'rooster-lms' );
	}

	public static function description(): string {
		return 'The organisations on the site with their current members, learners with access, enrolments and completions; with org_id, one organisation\'s figures per course (assigned, not started, in progress, completed) and its cohorts (class groups) with members, class period and how many members are behind (course unfinished with the period over or ending within 14 days). Answers "which organisations have the most learners", "how is organisation X doing", "who is behind their cohort\'s schedule" (then rooster_lms_learners with behind_cohort and the org_id).';
	}

	public static function all_time_by_default(): bool {
		return true;
	}

	public static function properties(): array {
		return self::org_properties() + array(
			'search' => array(
				'type'        => 'string',
				'description' => 'Organisations whose name contains these words.',
			),
		);
	}

	public function run( array $input ): array {
		$period = $this->period( $input );
		$org    = $this->org_id( $input );
		if ( null === $org ) {
			return $this->not_found( 'organisation' );
		}
		if ( $org > 0 ) {
			return $this->head( $period ) + $this->one( $org, $this->limit( $input ) );
		}
		return $this->head( $period ) + $this->all( $input, $period );
	}

	private function all( array $input, array $period ): array {
		global $wpdb;
		$limit  = $this->limit( $input );
		$search = trim( (string) ( $input['search'] ?? '' ) );
		$where  = SqlPart::of( ' WHERE o.status = 1' );
		if ( '' !== $search ) {
			$where = $where->add( ' AND o.name LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
		}
		$rows  = Db::rows(
			SqlPart::of(
				'SELECT o.id, o.parent_id, o.seat_limit, (SELECT COUNT(*) FROM %i m WHERE m.org_id = o.id AND m.left_at IS NULL) AS members, (SELECT COUNT(DISTINCT g.user_id) FROM %i g WHERE g.org_id = o.id AND g.revoked_at IS NULL) AS learners, (SELECT COUNT(*) FROM %i g WHERE g.org_id = o.id AND g.revoked_at IS NULL) AS grants, (SELECT COUNT(*) FROM %i g WHERE g.org_id = o.id AND g.revoked_at IS NULL',
				Db::table( 'org_members' ),
				Db::table( 'grants' ),
				Db::table( 'grants' ),
				Db::table( 'grants' )
			)
				->add( self::between( 'g.granted_at', $period ) )
				->add( ') AS grants_in_period, (SELECT COALESCE(SUM(s.completed), 0) FROM %i s WHERE s.org_id = o.id) AS completed FROM %i o', Db::table( 'org_course_stats' ), Db::table( 'orgs' ) )
				->add( $where )
				->add( ' ORDER BY members DESC, o.id LIMIT %d', $limit )
		);
		$names = $this->org_names( array_map( static fn( array $r ): int => (int) $r['id'], $rows ) );
		$out   = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'org_id'           => (int) $r['id'],
				'name'             => $names[ (int) $r['id'] ] ?? '',
				'parent_org_id'    => (int) $r['parent_id'],
				'members'          => (int) $r['members'],
				'learners'         => (int) $r['learners'],
				'course_grants'    => (int) $r['grants'],
				'grants_in_period' => (int) $r['grants_in_period'],
				'completions'      => (int) $r['completed'],
				'seat_limit'       => null === $r['seat_limit'] ? null : (int) $r['seat_limit'],
			);
		}
		return array(
			'rows' => $out,
			'note' => 'members = current members (any role); learners = members with an active course grant; course_grants = active (learner, course) pairs; grants_in_period = grants made in the period. For one organisation call again with its org_id.',
		);
	}

	private function one( int $org_id, int $limit ): array {
		$org   = Services::org_repo()->get( $org_id );
		$stats = Db::rows( 'SELECT course_id, assigned, not_started, in_progress, completed FROM %i WHERE org_id = %d ORDER BY assigned DESC, course_id LIMIT %d', Db::table( 'org_course_stats' ), $org_id, $limit );
		$ids   = array_map( static fn( array $r ): int => (int) $r['course_id'], $stats );
		$title = $this->course_titles( $ids );
		$per   = array();
		foreach ( $stats as $r ) {
			$per[] = array(
				'course_id'       => (int) $r['course_id'],
				'course'          => $title[ (int) $r['course_id'] ] ?? '',
				'assigned'        => (int) $r['assigned'],
				'not_started'     => (int) $r['not_started'],
				'in_progress'     => (int) $r['in_progress'],
				'completed'       => (int) $r['completed'],
				'completion_rate' => self::pct( (int) $r['completed'], (int) $r['assigned'] ),
			);
		}
		$cohorts = Services::cohort_repo()->for_org( $org_id, 0, false, 0, 0, null, $limit );
		$counts  = Services::cohort_repo()->member_counts( array_map( static fn( $c ): int => $c->id, $cohorts ) );
		$behind  = array();
		if ( array() !== $cohorts ) {
			$rows = Db::rows(
				SqlPart::of( 'SELECT g.cohort_id, COUNT(*) AS n FROM %i g JOIN %i e ON e.user_id = g.user_id AND e.course_id = g.course_id JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE g.revoked_at IS NULL AND e.status = 1 AND p.status <> 2', Db::table( 'grants' ), Db::table( 'enrolments' ), Db::table( 'progress' ) )
					->add( SqlPart::and_in( 'g.cohort_id', array_map( static fn( $c ): int => $c->id, $cohorts ) ) )
					->add( ' GROUP BY g.cohort_id' )
			);
			foreach ( $rows as $r ) {
				$behind[ (int) $r['cohort_id'] ] = (int) $r['n'];
			}
		}
		$ctitles = $this->course_titles( array_map( static fn( $c ): int => $c->course_id, $cohorts ) );
		$soon    = self::days_from_now( 14 );
		$out_c   = array();
		foreach ( $cohorts as $c ) {
			$over    = $c->ends_at < $soon;
			$out_c[] = array(
				'cohort_id'   => $c->id,
				'name'        => $c->name,
				'kind'        => $c->is_programme() ? 'programme' : 'course_intake',
				'course_id'   => $c->course_id,
				'course'      => $ctitles[ $c->course_id ] ?? '',
				'starts_at'   => self::local_day( $c->starts_at ),
				'ends_at'     => self::local_day( $c->ends_at ),
				'members'     => (int) ( $counts[ $c->id ] ?? 0 ),
				'unfinished'  => (int) ( $behind[ $c->id ] ?? 0 ),
				'behind'      => $over ? (int) ( $behind[ $c->id ] ?? 0 ) : 0,
				'period_over' => $c->ends_at < self::now(),
			);
		}
		$totals = Services::member_repo()->totals( $org_id );
		return array(
			'org_id'     => $org_id,
			'name'       => null === $org ? '' : ( $this->org_names( array( $org_id ) )[ $org_id ] ?? $org->name ),
			'status'     => null === $org ? '' : strtolower( $org->status->name ),
			'timezone'   => null === $org ? '' : $org->timezone,
			'language'   => null === $org ? '' : $org->lang,
			'seat_limit' => $org?->seat_limit,
			'members'    => $totals,
			'per_course' => $per,
			'cohorts'    => $out_c,
			'note'       => 'per_course figures are the organisation\'s stored summaries (assigned = current members with an active grant and a progress row). behind = members with the course unfinished whose cohort ended or ends within 14 days; the learners themselves: rooster_lms_learners with behind_cohort = true and this org_id.',
		);
	}
}
