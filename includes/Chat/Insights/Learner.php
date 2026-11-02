<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class Learner extends Report {

	public static function name(): string {
		return 'learner';
	}

	public static function label(): string {
		return __( 'One learner\'s record', 'rooster-lms' );
	}

	public static function description(): string {
		return 'One learner\'s learning record by learner_id (the N of "Learner #N" in other answers): every enrolment with its progress and last activity, the quiz attempts (passed, failed, average score), the certificates and the organisations the learner belongs to. The learner stays pseudonymised; never ask for or report a name or e-mail address.';
	}

	public static function all_time_by_default(): bool {
		return true;
	}

	public static function properties(): array {
		return array(
			'learner_id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'The learner (the N of Learner #N).',
			),
		);
	}

	public function run( array $input ): array {
		$user_id = (int) ( $input['learner_id'] ?? 0 );
		if ( $user_id <= 0 || null === Users::get( $user_id ) ) {
			return array( 'error' => 'No learner with this id. Find learners with rooster_lms_learners.' );
		}
		$rows   = Db::rows(
			'SELECT e.course_id, e.status AS enrolment_status, e.cycle, e.enrolled_at, e.access_until, e.ended_at, p.status, p.percent, p.items_done, p.items_total, p.started_at, p.completed_at, p.last_activity_at FROM %i e LEFT JOIN %i p ON p.user_id = e.user_id AND p.course_id = e.course_id AND p.cycle = e.cycle WHERE e.user_id = %d ORDER BY (p.last_activity_at IS NULL), p.last_activity_at DESC, e.enrolled_at DESC LIMIT 100',
			Db::table( 'enrolments' ),
			Db::table( 'progress' ),
			$user_id
		);
		$titles = $this->course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$enrol  = array();
		foreach ( $rows as $r ) {
			$enrol[] = array(
				'course_id'        => (int) $r['course_id'],
				'course'           => $titles[ (int) $r['course_id'] ] ?? '',
				'enrolment'        => match ( (int) $r['enrolment_status'] ) {
					1       => 'active',
					2       => 'expired',
					3       => 'ended',
					4       => 'pending',
					default => 'unknown',
				},
				'progress'         => strtolower( ( ProgressStatus::tryFrom( (int) ( $r['status'] ?? 0 ) ) ?? ProgressStatus::NOT_STARTED )->name ),
				'percent'          => (int) ( $r['percent'] ?? 0 ),
				'lessons_done'     => (int) ( $r['items_done'] ?? 0 ) . '/' . (int) ( $r['items_total'] ?? 0 ),
				'enrolled_at'      => self::local( $r['enrolled_at'] ),
				'started_at'       => self::local( $r['started_at'] ?? null ),
				'last_activity_at' => self::local( $r['last_activity_at'] ?? null ),
				'completed_at'     => self::local( $r['completed_at'] ?? null ),
				'access_until'     => self::local( $r['access_until'] ),
			);
		}
		$quiz  = Db::row(
			'SELECT COUNT(*) AS attempts, SUM(result = 1) AS passed, SUM(result = 2) AS failed, AVG(score_pct) AS avg_score, MAX(submitted_at) AS last_at FROM %i WHERE user_id = %d AND mode = 1 AND status IN (2, 3, 4)',
			Db::table( 'attempts' ),
			$user_id
		);
		$certs = Db::rows( 'SELECT course_id, kind, issued_at, expires_at, revoked_at FROM %i WHERE user_id = %d ORDER BY issued_at DESC LIMIT 50', Db::table( 'certificates' ), $user_id );
		$ctit  = $this->course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $certs ) );
		$out_c = array();
		foreach ( $certs as $c ) {
			$out_c[] = array(
				'course'     => $ctit[ (int) $c['course_id'] ] ?? '',
				'kind'       => 1 === (int) $c['kind'] ? 'course' : 'attendance',
				'issued_at'  => self::local_day( $c['issued_at'] ),
				'expires_at' => self::local_day( $c['expires_at'] ),
				'revoked'    => null !== $c['revoked_at'],
			);
		}
		$orgs  = array();
		$names = $this->org_names( array_map( static fn( $m ): int => $m->org_id, Services::member_repo()->memberships_of( $user_id ) ) );
		foreach ( $names as $id => $name ) {
			if ( $id > 0 ) {
				$orgs[] = array(
					'org_id' => $id,
					'name'   => $name,
				);
			}
		}
		return array(
			'learner'       => self::learner( $user_id ),
			'learner_id'    => $user_id,
			'today'         => \RoosterLMS\Core\Clock::site_today(),
			'enrolments'    => $enrol,
			'quizzes'       => array(
				'attempts'      => (int) ( $quiz['attempts'] ?? 0 ),
				'passed'        => (int) ( $quiz['passed'] ?? 0 ),
				'failed'        => (int) ( $quiz['failed'] ?? 0 ),
				'average_score' => null === ( $quiz['avg_score'] ?? null ) ? null : round( (float) $quiz['avg_score'], 1 ),
				'last_at'       => self::local( $quiz['last_at'] ?? null ),
			),
			'certificates'  => $out_c,
			'organisations' => $orgs,
			'note'          => 'Pseudonymised record: refer to the person as Learner #N.',
		);
	}
}
