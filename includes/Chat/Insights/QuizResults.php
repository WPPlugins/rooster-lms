<?php

namespace RoosterLMS\Chat\Insights;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Names;

defined( 'ABSPATH' ) || exit;

final class QuizResults extends Report {

	public static function name(): string {
		return 'quiz-results';
	}

	public static function label(): string {
		return __( 'Quiz results', 'rooster-lms' );
	}

	public static function description(): string {
		return 'Graded quiz results for a period: per quiz its course, attempts, learners, passed, failed, pass rate (%), failure rate, average score and the learners who failed it twice or more; sorted by failure rate. With quiz_id (the unit id of a quiz row) and questions = true: the questions of that quiz with how often each was answered wrongly, most missed first. Answers "which quizzes have the highest failure rate", "which questions are most often answered wrongly". Which learners failed: rooster_lms_learners with failed_attempts.';
	}

	public static function properties(): array {
		return array_merge(
			array(
				'quiz_id'   => array(
					'type'        => 'integer',
					'description' => 'One quiz (the quiz_id of a quiz row).',
				),
				'questions' => array(
					'type'        => 'boolean',
					'description' => 'With quiz_id: the per-question results instead of the quiz rows.',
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
		$limit = $this->limit( $input );
		$quiz  = (int) ( $input['quiz_id'] ?? 0 );
		if ( $quiz > 0 && ! empty( $input['questions'] ) ) {
			return $this->head( $period ) + $this->questions( $quiz, $period, $limit );
		}
		$where = SqlPart::of( ' WHERE a.mode = 1 AND a.status IN (2, 3, 4)' )->add( self::between( 'a.submitted_at', $period ) )->add( SqlPart::and_in( 'a.course_id', $courses ) );
		if ( $quiz > 0 ) {
			$where = $where->add( ' AND a.unit_id = %d', $quiz );
		}
		$rows = Db::rows(
			SqlPart::of( 'SELECT a.unit_id, a.course_id, COUNT(*) AS attempts, COUNT(DISTINCT a.user_id) AS learners, SUM(a.result = 1) AS passed, SUM(a.result = 2) AS failed, AVG(a.score_pct) AS avg_score, AVG(a.duration_sec) AS avg_sec FROM %i a', Db::table( 'attempts' ) )
				->add( $where )
				->add( ' GROUP BY a.unit_id, a.course_id ORDER BY (SUM(a.result = 2) / COUNT(*)) DESC, attempts DESC LIMIT %d', $limit )
		);
		$twice = array();
		if ( array() !== $rows ) {
			$units = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) ) );
			foreach ( Db::rows(
				SqlPart::of( 'SELECT t.unit_id, t.course_id, COUNT(*) AS n FROM (SELECT f.unit_id, f.course_id, f.user_id FROM %i f WHERE f.mode = 1 AND f.result = 2 AND f.status IN (2, 3, 4)', Db::table( 'attempts' ) )
					->add( SqlPart::and_in( 'f.unit_id', $units ) )
					->add( ' GROUP BY f.unit_id, f.course_id, f.user_id HAVING COUNT(*) >= 2) t GROUP BY t.unit_id, t.course_id' )
			) as $r ) {
				$twice[ (int) $r['unit_id'] . ':' . (int) $r['course_id'] ] = (int) $r['n'];
			}
		}
		$quizzes = $this->unit_titles( array_map( static fn( array $r ): int => (int) $r['unit_id'], $rows ) );
		$titles  = $this->course_titles( array_map( static fn( array $r ): int => (int) $r['course_id'], $rows ) );
		$out     = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'quiz_id'       => (int) $r['unit_id'],
				'quiz'          => $quizzes[ (int) $r['unit_id'] ] ?? '',
				'course_id'     => (int) $r['course_id'],
				'course'        => $titles[ (int) $r['course_id'] ] ?? '',
				'attempts'      => (int) $r['attempts'],
				'learners'      => (int) $r['learners'],
				'passed'        => (int) $r['passed'],
				'failed'        => (int) $r['failed'],
				'pass_rate'     => self::pct( (int) $r['passed'], (int) $r['attempts'] ),
				'failure_rate'  => self::pct( (int) $r['failed'], (int) $r['attempts'] ),
				'average_score' => null === $r['avg_score'] ? null : round( (float) $r['avg_score'], 1 ),
				'average_min'   => null === $r['avg_sec'] ? null : round( (float) $r['avg_sec'] / 60, 1 ),
				'failed_twice'  => $twice[ (int) $r['unit_id'] . ':' . (int) $r['course_id'] ] ?? 0,
			);
		}
		return $this->head( $period ) + array(
			'rows' => $out,
			'note' => 'Graded quizzes only (practice and survey attempts are left out); pass_rate and failure_rate are shares of the attempts; failed_twice counts learners with two or more failed attempts, all time. For the questions of a quiz call again with quiz_id and questions = true.',
		);
	}

	private function questions( int $unit_id, array $period, int $limit ): array {
		$rows  = Db::rows(
			SqlPart::of( 'SELECT aa.question_id, COUNT(*) AS answered, SUM(aa.verdict = 3) AS wrong, SUM(aa.verdict = 2) AS partial, SUM(aa.verdict = 1) AS correct, SUM(aa.verdict = 0) AS pending, AVG(aa.response_ms) AS avg_ms FROM %i aa JOIN %i a ON a.id = aa.attempt_id WHERE a.unit_id = %d AND a.mode = 1 AND a.status IN (2, 3, 4)', Db::table( 'attempt_answers' ), Db::table( 'attempts' ), $unit_id )
				->add( self::between( 'a.submitted_at', $period ) )
				->add( ' GROUP BY aa.question_id ORDER BY (SUM(aa.verdict = 3) / COUNT(*)) DESC, answered DESC LIMIT %d', $limit )
		);
		$texts = array();
		try {
			foreach ( Services::quiz_repo()->view( $unit_id, Names::display_language(), 'insights' )->questions as $q ) {
				$texts[ $q->id ] = array( strtolower( $q->type->name ), mb_substr( trim( wp_strip_all_tags( (string) $q->text ) ), 0, 200 ) );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$out = array();
		foreach ( $rows as $r ) {
			$id    = (int) $r['question_id'];
			$out[] = array(
				'question_id' => $id,
				'question'    => $texts[ $id ][1] ?? '',
				'type'        => (string) ( $texts[ $id ][0] ?? '' ),
				'answered'    => (int) $r['answered'],
				'wrong'       => (int) $r['wrong'],
				'partial'     => (int) $r['partial'],
				'correct'     => (int) $r['correct'],
				'wrong_rate'  => self::pct( (int) $r['wrong'], (int) $r['answered'] ),
				'avg_seconds' => null === $r['avg_ms'] ? null : round( (float) $r['avg_ms'] / 1000, 1 ),
			);
		}
		return array(
			'quiz_id'   => $unit_id,
			'quiz'      => $this->unit_titles( array( $unit_id ) )[ $unit_id ] ?? '',
			'questions' => $out,
			'note'      => 'Most often missed first; wrong_rate is the share of wrong answers among the answers given in the period.',
		);
	}
}
