<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\Item;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Domain\Users;
use RoosterLMS\I18n\Names;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class TimingReport {

	public const GROUPS = array( 'question', 'learner', 'cohort' );

	public const OUTCOMES = array(
		1 => 'correct',
		2 => 'partial',
		3 => 'wrong',
		8 => 'timed_out',
	);

	private const LEARNER_BATCH = 500;

	public function per_question( int $item_id, int $org_id, int $cohort_id, OrgScope $scope ): array {
		$item = $this->authorize( $item_id, $org_id, $cohort_id, $scope );
		return $this->question_report( $item, $org_id, $cohort_id, $this->members_sql( $item, $org_id, $scope ) );
	}

	public function per_cohort( int $item_id, int $org_id, OrgScope $scope ): array {
		$item = $this->authorize( $item_id, $org_id, 0, $scope );
		return $this->cohort_report( $item, $org_id, $this->members_sql( $item, $org_id, $scope ) );
	}

	public function per_learner( int $item_id, int $org_id, int $cohort_id, OrgScope $scope, int $user_id = 0, bool $all = false ): array {
		$item      = $this->authorize( $item_id, $org_id, $cohort_id, $scope );
		$questions = $this->questions( $item );
		$chosen    = $this->chosen_attempts( $item, $org_id, $cohort_id, $user_id, $all, $this->members_sql( $item, $org_id, $scope ) );
		$learners  = $this->learners( $chosen, $questions );
		return array(
			'questions' => array_values( $questions ),
			'learners'  => $learners,
		);
	}

	public function rows( string $group, int $item_id, int $org_id, int $cohort_id, OrgScope $scope, int $user_id = 0, bool $all = false ): iterable {
		if ( ! in_array( $group, self::GROUPS, true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'group' ) );
		}
		$item    = $this->authorize( $item_id, $org_id, 'cohort' === $group ? 0 : $cohort_id, $scope );
		$members = $this->members_sql( $item, $org_id, $scope );
		return match ( $group ) {
			'question' => self::question_rows( $this->question_report( $item, $org_id, $cohort_id, $members )['rows'] ),
			'cohort' => self::cohort_rows( $this->cohort_report( $item, $org_id, $members )['cohorts'] ),
			default => $this->learner_rows( $item, $org_id, $cohort_id, $user_id, $all, $members ),
		};
	}

	public function can_view( int $item_id, int $org_id, OrgScope $scope ): bool {
		if ( $scope->user_id() <= 0 ) {
			return false;
		}
		if ( $scope->can_view_reports( $org_id ) ) {
			return true;
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		return null !== $item && self::edits( $item, $scope );
	}

	private static function edits( Item $item, OrgScope $scope ): bool {
		$course = Services::course_repo()->get( $item->course_id );
		$post   = null === $course ? 0 : (int) $course->home_post_id;
		return $post > 0 && Users::can( $scope->user_id(), 'edit_post', $post );
	}

	public function members_sql( Item $item, int $org_id, OrgScope $scope ): SqlPart {
		if ( $org_id <= 0 ) {
			return SqlPart::of( '' );
		}
		$units = $scope->unit_scope( $org_id, OrgScope::REPORT_MASK );
		if ( null === $units || self::edits( $item, $scope ) ) {
			return SqlPart::of( '' );
		}
		global $wpdb;
		return SqlPart::of( ' AND a.user_id IN (SELECT rlm.user_id FROM %i rlm WHERE rlm.org_id = %d AND rlm.left_at IS NULL', Db::table( 'org_members' ), $org_id )->add( \RoosterLMS\Orgs\Branch::where( $scope, $org_id, 'rlm', OrgScope::REPORT_MASK ) )->add( ')' );
	}

	private function question_report( Item $item, int $org_id, int $cohort_id, SqlPart $members ): array {
		$questions = $this->questions( $item );
		$acc       = array();
		foreach ( $this->aggregates( $item, $org_id, $cohort_id, false, $members ) as $row ) {
			$acc[ (int) $row['question_id'] ][] = $row;
		}
		return self::assemble( $questions, $acc );
	}

	private function cohort_report( Item $item, int $org_id, SqlPart $members ): array {
		$questions = $this->questions( $item );
		$by_cohort = array();
		foreach ( $this->aggregates( $item, $org_id, 0, true, $members ) as $row ) {
			$by_cohort[ (int) $row['cohort_id'] ][ (int) $row['question_id'] ][] = $row;
		}
		ksort( $by_cohort );
		$names = self::cohort_names( array_keys( $by_cohort ) );
		$out   = array();
		foreach ( $by_cohort as $cohort_id => $acc ) {
			$report = self::assemble( $questions, $acc );
			$out[]  = array(
				'cohort_id' => $cohort_id,
				'org_id'    => $names[ $cohort_id ]['org_id'] ?? $org_id,
				'name'      => $names[ $cohort_id ]['name'] ?? '',
				'rows'      => $report['rows'],
				'totals'    => $report['totals'],
			);
		}
		return array( 'cohorts' => $out );
	}

	private function aggregates( Item $item, int $org_id, int $cohort_id, bool $per_cohort, SqlPart $members ): array {
		global $wpdb;
		$ms     = self::ms_sql();
		$select = SqlPart::of( ( $per_cohort ? 'a.cohort_id, ' : '' ) . 'aa.question_id, ' )->add( self::outcome_sql() )->add( ' AS outcome, COUNT(*) AS n, SUM(' )->add( $ms )->add( ') AS total_ms, MIN(' )->add( $ms )->add( ') AS min_ms, MAX(' )->add( $ms )->add( ') AS max_ms, SUM(a.release_at IS NOT NULL AND a.released_at IS NULL) AS withheld' );
		$group  = ( $per_cohort ? 'a.cohort_id, ' : '' ) . 'aa.question_id, outcome';
		$sql    = SqlPart::of( 'SELECT STRAIGHT_JOIN ' )->add( $select )->add( SqlPart::of( ' FROM %i a FORCE INDEX (%i) JOIN %i aa ON aa.attempt_id = a.id WHERE ', Db::table( 'attempts' ), self::index( $org_id, $cohort_id ), Db::table( 'attempt_answers' ) ) )->add( self::scope_sql( $item, $org_id, $cohort_id, false ) )->add( $members )->add( ' AND ' )->add( self::answered_sql() )->add( ' GROUP BY ' . $group . ' ORDER BY NULL' );
		return Db::rows( $sql );
	}

	private static function index( int $org_id, int $cohort_id ): string {
		if ( $cohort_id > 0 ) {
			return 'by_cohort_unit';
		}
		return $org_id > 0 ? 'by_org_unit' : 'by_unit_status';
	}

	public function chosen_attempts( Item $item, int $org_id, int $cohort_id, int $user_id, bool $all, SqlPart $members, bool $sequential = true ): array {
		global $wpdb;
		$index = $user_id > 0 ? 'numbering' : self::index( $org_id, $cohort_id );
		$sql   = SqlPart::of( 'SELECT a.id, a.user_id, a.attempt_no, a.cycle, a.score_pct, a.submitted_at, a.release_at, a.released_at, a.org_id, a.cohort_id FROM %i a FORCE INDEX (%i) WHERE ', Db::table( 'attempts' ), $index )->add( self::scope_sql( $item, $org_id, $cohort_id, $sequential ) )->add( $members )->add( $user_id > 0 ? SqlPart::of( ' AND a.user_id = %d', $user_id ) : SqlPart::of( '' ) )->add( ' ORDER BY a.user_id, a.id' );
		$best  = array();
		$out   = array();
		foreach ( Db::rows( $sql ) as $r ) {
			$row  = array(
				'id'           => (int) $r['id'],
				'user_id'      => (int) $r['user_id'],
				'attempt_no'   => (int) $r['attempt_no'],
				'cycle'        => (int) $r['cycle'],
				'submitted_at' => null === $r['submitted_at'] ? null : (string) $r['submitted_at'],
				'withheld'     => null !== $r['release_at'] && null === $r['released_at'],
				'release_at'   => null === $r['release_at'] ? null : (string) $r['release_at'],
				'org_id'       => (int) $r['org_id'],
				'cohort_id'    => (int) $r['cohort_id'],
			);
			$rank = null === $r['score_pct'] ? -1.0 : (float) $r['score_pct'];
			if ( $all ) {
				$out[] = $row;
				continue;
			}
			if ( ! isset( $best[ $row['user_id'] ] ) || $rank >= $best[ $row['user_id'] ][0] ) {
				$best[ $row['user_id'] ] = array( $rank, $row );
			}
		}
		if ( ! $all ) {
			foreach ( $best as $pair ) {
				$out[] = $pair[1];
			}
		}
		return $out;
	}

	private static function answers_of( array $attempt_ids ): array {
		if ( array() === $attempt_ids ) {
			return array();
		}
		global $wpdb;
		$sql = SqlPart::of( 'SELECT aa.attempt_id, aa.question_id, ' )->add( self::outcome_sql() )->add( ' AS outcome, ' )->add( self::ms_sql() )->add( ' AS ms' )->add( SqlPart::of( ' FROM %i aa WHERE aa.attempt_id IN (' . implode( ',', array_fill( 0, count( $attempt_ids ), '%d' ) ) . ') AND ', array_merge( array( Db::table( 'attempt_answers' ) ), $attempt_ids ) ) )->add( self::answered_sql() );
		$out = array();
		foreach ( Db::rows( $sql ) as $r ) {
			$out[ (int) $r['attempt_id'] ][ (int) $r['question_id'] ] = array(
				'outcome'     => (int) $r['outcome'],
				'response_ms' => (int) $r['ms'],
			);
		}
		return $out;
	}

	private function learners( array $chosen, array $questions ): array {
		$answers = self::answers_of( array_map( static fn( array $a ): int => $a['id'], $chosen ) );
		$by_user = array();
		foreach ( $chosen as $attempt ) {
			$by_user[ $attempt['user_id'] ][] = $attempt;
		}
		$out = array();
		foreach ( $by_user as $user_id => $attempts ) {
			$stats = self::blank();
			$list  = array();
			$held  = 0;
			foreach ( $attempts as $attempt ) {
				$rows = array();
				foreach ( $questions as $qid => $q ) {
					if ( ! isset( $answers[ $attempt['id'] ][ $qid ] ) ) {
						continue;
					}
					$answer = $answers[ $attempt['id'] ][ $qid ];
					self::add( $stats, $answer['outcome'], 1, $answer['response_ms'], $answer['response_ms'], $answer['response_ms'], $attempt['withheld'] ? 1 : 0 );
					$rows[] = array(
						'question_id' => $qid,
						'outcome'     => self::OUTCOMES[ $answer['outcome'] ] ?? '',
						'response_ms' => $answer['response_ms'],
					);
				}
				$held  += $attempt['withheld'] ? 1 : 0;
				$list[] = array(
					'attempt_id'   => $attempt['id'],
					'attempt_no'   => $attempt['attempt_no'],
					'cycle'        => $attempt['cycle'],
					'submitted_at' => $attempt['submitted_at'],
					'withheld'     => $attempt['withheld'],
					'release_at'   => $attempt['release_at'],
					'answers'      => $rows,
				);
			}
			$summary = self::finish( $stats );
			$out[]   = array(
				'user_id'         => (int) $user_id,
				'n'               => $summary['n'],
				'share_correct'   => $summary['share_correct'],
				'outcomes'        => $summary['outcomes'],
				'mean_correct_ms' => $summary['mean_correct_ms'],
				'mean_wrong_ms'   => $summary['mean_wrong_ms'],
				'withheld'        => $held,
				'attempts'        => $list,
			);
		}
		return $out;
	}

	private static function question_rows( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield self::flat( $row );
		}
	}

	private static function cohort_rows( array $cohorts ): \Generator {
		foreach ( $cohorts as $cohort ) {
			foreach ( $cohort['rows'] as $row ) {
				yield array(
					'cohort_id' => $cohort['cohort_id'],
					'cohort'    => $cohort['name'],
				) + self::flat( $row );
			}
		}
	}

	private function learner_rows( Item $item, int $org_id, int $cohort_id, int $user_id, bool $all, SqlPart $members ): \Generator {
		$questions = $this->questions( $item );
		$by_user   = array();
		foreach ( $this->chosen_attempts( $item, $org_id, $cohort_id, $user_id, $all, $members ) as $attempt ) {
			$by_user[ $attempt['user_id'] ][] = $attempt;
		}
		foreach ( array_chunk( $by_user, self::LEARNER_BATCH ) as $batch ) {
			foreach ( $this->learners( array_merge( ...$batch ), $questions ) as $learner ) {
				foreach ( $learner['attempts'] as $attempt ) {
					foreach ( $attempt['answers'] as $answer ) {
						$q = $questions[ $answer['question_id'] ];
						yield array(
							'user_id'                 => $learner['user_id'],
							'attempt_id'              => $attempt['attempt_id'],
							'attempt_no'              => $attempt['attempt_no'],
							'cycle'                   => $attempt['cycle'],
							'submitted_at'            => $attempt['submitted_at'],
							'withheld'                => $attempt['withheld'],
							'release_at'              => $attempt['release_at'],
							'question_id'             => $answer['question_id'],
							'position'                => $q['position'],
							'question'                => $q['text'],
							'outcome'                 => $answer['outcome'],
							'response_ms'             => $answer['response_ms'],
							'learner_mean_correct_ms' => $learner['mean_correct_ms'],
							'learner_mean_wrong_ms'   => $learner['mean_wrong_ms'],
						);
					}
				}
			}
		}
	}

	private static function flat( array $row ): array {
		$out = array(
			'question_id'   => $row['question_id'],
			'position'      => $row['position'],
			'question'      => $row['text'],
			'n'             => $row['n'],
			'withheld'      => $row['withheld'],
			'share_correct' => $row['share_correct'],
		);
		foreach ( self::OUTCOMES as $slug ) {
			foreach ( array( 'count', 'mean_ms', 'min_ms', 'max_ms' ) as $field ) {
				$out[ $slug . '_' . $field ] = $row['outcomes'][ $slug ][ $field ];
			}
		}
		$out['mean_correct_ms'] = $row['mean_correct_ms'];
		$out['mean_wrong_ms']   = $row['mean_wrong_ms'];
		return $out;
	}

	public function authorize( int $item_id, int $org_id, int $cohort_id, OrgScope $scope ): Item {
		$item = $item_id > 0 ? ( Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null ) : null;
		$unit = null === $item ? null : ( Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null );
		if ( null === $item || null === $unit || UnitType::QUIZ !== $unit->type ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $this->can_view( $item_id, $org_id, $scope ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( $cohort_id > 0 ) {
			$cohort = Services::cohort_repo()->get( $cohort_id );
			if ( null === $cohort || ( $org_id > 0 && $cohort->org_id !== $org_id ) ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
		}
		return $item;
	}

	private function questions( Item $item ): array {
		$list   = Services::quiz_repo()->questions( $item->unit_id, false );
		$pinned = array();
		foreach ( $list as $q ) {
			if ( $q['version_id'] > 0 ) {
				$pinned[ $q['id'] ] = $q['version_id'];
			}
		}
		$displays = array() === $pinned ? array() : Services::quiz_repo()->displays( $item->unit_id, $pinned, Names::display_language() );
		$out      = array();
		foreach ( $list as $q ) {
			$text            = isset( $displays[ $q['id'] ] ) ? $displays[ $q['id'] ]->text : '';
			$out[ $q['id'] ] = array(
				'question_id' => $q['id'],
				'uuid'        => $q['uuid'],
				'position'    => $q['position'],
				'type'        => $q['type']->slug(),
				'text'        => trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ),
				'active'      => 1 === $q['state'] && $q['version_id'] > 0,
			);
		}
		return $out;
	}

	private static function assemble( array $questions, array $acc ): array {
		$rows  = array();
		$total = self::blank();
		foreach ( $questions as $qid => $q ) {
			if ( ! $q['active'] && ! isset( $acc[ $qid ] ) ) {
				continue;
			}
			$stats = self::blank();
			foreach ( $acc[ $qid ] ?? array() as $r ) {
				$args = array( (int) $r['outcome'], (int) $r['n'], (int) round( (float) $r['total_ms'] ), (int) $r['min_ms'], (int) $r['max_ms'], (int) $r['withheld'] );
				self::add( $stats, ...$args );
				self::add( $total, ...$args );
			}
			$rows[] = array(
				'question_id' => $qid,
				'uuid'        => $q['uuid'],
				'position'    => $q['position'],
				'type'        => $q['type'],
				'text'        => $q['text'],
			) + self::finish( $stats );
		}
		return array(
			'rows'   => $rows,
			'totals' => self::finish( $total ),
		);
	}

	private static function blank(): array {
		$outcomes = array();
		foreach ( self::OUTCOMES as $slug ) {
			$outcomes[ $slug ] = array(
				'count' => 0,
				'total' => 0,
				'min'   => null,
				'max'   => null,
			);
		}
		return array(
			'withheld' => 0,
			'outcomes' => $outcomes,
		);
	}

	private static function add( array &$acc, int $outcome, int $n, int $total, int $min, int $max, int $withheld ): void {
		$slug = self::OUTCOMES[ $outcome ] ?? null;
		if ( null === $slug || $n <= 0 ) {
			return;
		}
		$o                        = $acc['outcomes'][ $slug ];
		$acc['outcomes'][ $slug ] = array(
			'count' => $o['count'] + $n,
			'total' => $o['total'] + $total,
			'min'   => null === $o['min'] ? $min : min( $o['min'], $min ),
			'max'   => null === $o['max'] ? $max : max( $o['max'], $max ),
		);
		$acc['withheld']         += $withheld;
	}

	private static function finish( array $acc ): array {
		$n        = 0;
		$outcomes = array();
		foreach ( $acc['outcomes'] as $slug => $o ) {
			$n                += $o['count'];
			$outcomes[ $slug ] = array(
				'count'   => $o['count'],
				'mean_ms' => $o['count'] > 0 ? (int) round( $o['total'] / $o['count'] ) : null,
				'min_ms'  => $o['min'],
				'max_ms'  => $o['max'],
			);
		}
		return array(
			'n'               => $n,
			'withheld'        => $acc['withheld'],
			'share_correct'   => $n > 0 ? round( $outcomes['correct']['count'] / $n, 4 ) : null,
			'outcomes'        => $outcomes,
			'mean_correct_ms' => $outcomes['correct']['mean_ms'],
			'mean_wrong_ms'   => $outcomes['wrong']['mean_ms'],
		);
	}

	private static function cohort_names( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return array();
		}
		$out = array();
		foreach ( Db::rows( 'SELECT id, org_id, name FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'cohorts' ) ), $ids ) ) as $r ) {
			$out[ (int) $r['id'] ] = array(
				'org_id' => (int) $r['org_id'],
				'name'   => (string) $r['name'],
			);
		}
		return $out;
	}

	private static function scope_sql( Item $item, int $org_id, int $cohort_id, bool $sequential ): SqlPart {
		global $wpdb;
		if ( $cohort_id > 0 ) {
			$sql = SqlPart::of( 'a.cohort_id = %d AND ', $cohort_id );
		} else {
			$sql = $org_id > 0 ? SteeredAttempts::pinned( 'a', 'a.org_id', $org_id, SteeredAttempts::multi_org( $org_id ) )->add( ' AND ' ) : SqlPart::of( '' );
		}
		$sql = $sql->add( SqlPart::of( 'a.unit_id = %d AND a.status IN (%d, %d) AND a.item_id = %d', $item->unit_id, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value, $item->id ) );
		return $sequential ? $sql->add( SqlPart::of( ' AND a.delivery = %d', Delivery::SEQUENTIAL->value ) ) : $sql;
	}

	private static function answered_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of(
			'aa.seq > 0 AND ((aa.flags & %d) <> 0 OR (aa.verdict IN (%d, %d, %d) AND aa.response_ms IS NOT NULL))',
			AttemptRepository::FLAG_TIMED_OUT,
			AnswerVerdict::CORRECT->value,
			AnswerVerdict::PARTIAL->value,
			AnswerVerdict::WRONG->value
		);
	}

	private static function outcome_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of( 'CASE WHEN (aa.flags & %d) <> 0 THEN %d ELSE aa.verdict END', AttemptRepository::FLAG_TIMED_OUT, AttemptRepository::FLAG_TIMED_OUT );
	}

	private static function ms_sql(): SqlPart {
		global $wpdb;
		return SqlPart::of( 'CASE WHEN (aa.flags & %d) <> 0 THEN aa.limit_ms ELSE aa.response_ms END', AttemptRepository::FLAG_TIMED_OUT );
	}
}
