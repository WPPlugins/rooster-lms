<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class AttemptRepository {

	public const FLAG_IMPORTED = 1;

	public const FLAG_AWARDED = 2;

	public const FLAG_SURVEY = 4;

	public const FLAG_TIMED_OUT = 8;

	public const FLAG_CORRECTED = 16;

	public const FLAG_HELP = 32;

	public const FLAG_BLANK = 64;

	public const FLAG_RETRY = 128;

	public const KEEPS_GRADE = 15;

	private array $attempts = array();

	private array $answers = array();

	public function get( int $id ): ?Attempt {
		if ( $id <= 0 ) {
			return null;
		}
		if ( isset( $this->attempts[ $id ] ) ) {
			return $this->attempts[ $id ];
		}
		$row = Db::row( 'SELECT * FROM %i WHERE id = %d', Db::table( 'attempts' ), $id );
		if ( null === $row ) {
			return null;
		}
		$this->attempts[ $id ] = Attempt::from_row( $row );
		return $this->attempts[ $id ];
	}

	public function prime( Attempt $attempt, ?array $answers = null ): void {
		$this->attempts[ $attempt->id ] = $attempt;
		if ( null === $answers ) {
			unset( $this->answers[ $attempt->id ] );
		} else {
			$this->answers[ $attempt->id ] = $answers;
		}
	}

	public function forget( ?int $id = null ): void {
		if ( null === $id ) {
			$this->attempts = array();
			$this->answers  = array();
			return;
		}
		unset( $this->attempts[ $id ], $this->answers[ $id ] );
	}

	public function by_token( string $token ): ?Attempt {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $token ) ) {
			return null;
		}
		$row = Db::row( 'SELECT * FROM %i WHERE token = %s', Db::table( 'attempts' ), $token );
		return null === $row ? null : Attempt::from_row( $row );
	}

	public function for_learner( int $user_id, int $item_id, int $cycle ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d ORDER BY attempt_no', Db::table( 'attempts' ), $user_id, $item_id, $cycle ) as $row ) {
			$out[] = Attempt::from_row( $row );
		}
		return $out;
	}

	public function answers( int $attempt_id ): array {
		if ( isset( $this->answers[ $attempt_id ] ) ) {
			return $this->answers[ $attempt_id ];
		}
		$out = array();
		$rows = Db::rows( "SELECT aa.question_id, aa.version_id, aa.shown_version_id, aa.response, aa.verdict, aa.points, aa.graded_by, aa.graded_at, aa.feedback, aa.position, aa.flags, aa.seq, aa.limit_ms, aa.shown_at, aa.deadline_at, aa.answered_at, aa.response_ms, aa.hidden_ms, aa.first_input_ms, aa.last_change_ms, aa.changes, aa.confidence, v.question_id AS v_question_id, v.version_no AS v_version_no, v.points AS v_points, v.answer_key AS v_answer_key, s.display AS s_display, s.exact AS s_exact, w.question_id AS w_question_id, w.version_no AS w_version_no, w.points AS w_points, w.answer_key AS w_answer_key, t.display AS t_display, t.exact AS t_exact FROM %i aa LEFT JOIN %i v ON v.id = aa.version_id LEFT JOIN %i s ON s.version_id = aa.version_id AND s.lang = '' LEFT JOIN %i w ON w.id = aa.shown_version_id LEFT JOIN %i t ON t.version_id = aa.shown_version_id AND t.lang = '' WHERE aa.attempt_id = %d ORDER BY aa.question_id", Db::table( 'attempt_answers' ), Db::table( 'question_versions' ), Db::table( 'question_snapshots' ), Db::table( 'question_versions' ), Db::table( 'question_snapshots' ), $attempt_id );
		foreach ( $rows as $row ) {
			$out[ (int) $row['question_id'] ] = self::answer( $row );
			self::prime_pin( (int) $row['version_id'], $row, 'v', 's' );
			self::prime_pin( (int) $row['shown_version_id'], $row, 'w', 't' );
		}
		$this->answers[ $attempt_id ] = $out;
		return $out;
	}

	private static function prime_pin( int $version_id, array $row, string $v, string $s ): void {
		if ( $version_id <= 0 || null === ( $row[ $v . '_question_id' ] ?? null ) ) {
			return;
		}
		\RoosterLMS\Domain\Services::quiz_repo()->prime_version(
			array(
				'id'          => $version_id,
				'question_id' => $row[ $v . '_question_id' ],
				'version_no'  => $row[ $v . '_version_no' ],
				'points'      => $row[ $v . '_points' ],
				'answer_key'  => $row[ $v . '_answer_key' ],
			)
		);
		if ( null === $row[ $s . '_display' ] ) {
			\RoosterLMS\Domain\Services::snapshots()->prime_missing( $version_id );
		} else {
			\RoosterLMS\Domain\Services::snapshots()->prime( $version_id, '', (string) $row[ $s . '_display' ], 1 === (int) $row[ $s . '_exact' ] );
		}
	}

	public static function pinned_order( int $unit_id, array $answers ): array {
		$positioned = array() !== $answers;
		foreach ( $answers as $answer ) {
			$positioned = $positioned && (int) ( $answer['position'] ?? 0 ) > 0;
		}
		$out = array();
		if ( $positioned ) {
			uasort( $answers, static fn( array $a, array $b ): int => (int) $a['position'] <=> (int) $b['position'] );
			foreach ( $answers as $question_id => $answer ) {
				$out[ (int) $question_id ] = self::shown( $answer );
			}
			return $out;
		}
		foreach ( \RoosterLMS\Domain\Services::quiz_repo()->questions( $unit_id, false ) as $q ) {
			if ( isset( $answers[ $q['id'] ] ) ) {
				$out[ $q['id'] ] = self::shown( $answers[ $q['id'] ] );
			}
		}
		foreach ( $answers as $question_id => $answer ) {
			if ( ! isset( $out[ (int) $question_id ] ) ) {
				$out[ (int) $question_id ] = self::shown( $answer );
			}
		}
		return $out;
	}

	public static function shown( array $answer ): int {
		$shown = (int) ( $answer['shown_version_id'] ?? 0 );
		return $shown > 0 ? $shown : (int) $answer['version_id'];
	}

	public function best_score( int $user_id, int $item_id, int $cycle ): ?float {
		global $wpdb;
		$value = Db::value( SqlPart::of( 'SELECT MAX(score_pct) FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d AND status = %d AND ', Db::table( 'attempts' ), $user_id, $item_id, $cycle, AttemptStatus::GRADED->value )->add( Attempt::visible_sql() ) );
		return null === $value ? null : (float) $value;
	}

	public function passed( int $user_id, int $item_id, int $cycle ): bool {
		global $wpdb;
		return null !== Db::value( SqlPart::of( 'SELECT 1 FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d AND result = %d AND ', Db::table( 'attempts' ), $user_id, $item_id, $cycle, QuizResult::PASSED->value )->add( Attempt::visible_sql() . ' LIMIT 1' ) );
	}

	public static function answer( array $row ): array {
		$response = json_decode( (string) $row['response'], true );
		$shown    = (int) ( $row['shown_version_id'] ?? 0 );
		return array(
			'version_id'       => (int) $row['version_id'],
			'shown_version_id' => $shown > 0 ? $shown : (int) $row['version_id'],
			'response'         => is_array( $response ) ? $response : array(),
			'verdict'          => AnswerVerdict::tryFrom( (int) $row['verdict'] ) ?? AnswerVerdict::PENDING,
			'points'           => null === $row['points'] ? null : (float) $row['points'],
			'graded_by'        => (int) ( $row['graded_by'] ?? 0 ),
			'graded_at'        => isset( $row['graded_at'] ) ? (string) $row['graded_at'] : null,
			'feedback'         => isset( $row['feedback'] ) ? (string) $row['feedback'] : null,
			'position'         => (int) ( $row['position'] ?? 0 ),
			'flags'            => (int) ( $row['flags'] ?? 0 ),
			'seq'              => (int) ( $row['seq'] ?? 0 ),
			'limit_ms'         => (int) ( $row['limit_ms'] ?? 0 ),
			'shown_at'         => isset( $row['shown_at'] ) ? (string) $row['shown_at'] : null,
			'deadline_at'      => isset( $row['deadline_at'] ) ? (string) $row['deadline_at'] : null,
			'answered_at'      => isset( $row['answered_at'] ) ? (string) $row['answered_at'] : null,
			'response_ms'      => isset( $row['response_ms'] ) ? (int) $row['response_ms'] : null,
			'hidden_ms'        => isset( $row['hidden_ms'] ) ? (int) $row['hidden_ms'] : null,
			'first_input_ms'   => isset( $row['first_input_ms'] ) ? (int) $row['first_input_ms'] : null,
			'last_change_ms'   => isset( $row['last_change_ms'] ) ? (int) $row['last_change_ms'] : null,
			'changes'          => (int) ( $row['changes'] ?? 0 ),
			'confidence'       => (int) ( $row['confidence'] ?? 0 ),
		);
	}
}
