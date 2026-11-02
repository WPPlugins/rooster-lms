<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\AttemptRepository;
use RoosterLMS\Assessment\AttemptRule;
use RoosterLMS\Assessment\AttemptService;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Assessment\ResponseValidator;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Notify\NotificationKey;

defined( 'ABSPATH' ) || exit;

final class AnswerCorrections {

	public const RESPONSE = 1;
	public const MANUAL   = 2;

	public const REASON_MAX = 500;

	public function correct( int $attempt_id, int $question_id, array $input, Actor $staff ): array {
		$rows = $this->correct_many(
			$attempt_id,
			array( $question_id => $input ),
			array(
				'reason'    => $input['reason'] ?? '',
				'notify'    => $input['notify'] ?? false,
				'report_id' => $input['report_id'] ?? 0,
				'force'     => true,
			),
			$staff
		);
		return $rows[0] ?? array();
	}

	public function correct_many( int $attempt_id, array $changes, array $common, Actor $staff ): array {
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $staff->is_trusted() && ( $staff->is_learner() || ! self::may_correct( $staff->user_id, $attempt ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$reason = is_string( $common['reason'] ?? null ) ? (string) $common['reason'] : '';
		if ( ! mb_check_encoding( $reason, 'UTF-8' ) || mb_strlen( $reason ) > self::REASON_MAX ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'reason' ) );
		}
		$reason = trim( sanitize_textarea_field( $reason ) );
		$clean  = array();
		foreach ( $changes as $question_id => $input ) {
			$mode = 'manual' === ( $input['mode'] ?? '' ) ? self::MANUAL : ( 'response' === ( $input['mode'] ?? '' ) ? self::RESPONSE : 0 );
			if ( 0 === $mode || (int) $question_id <= 0 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'mode' ) );
			}
			if ( self::MANUAL === $mode && '' === $reason ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'reason' ) );
			}
			$clean[ (int) $question_id ] = array( 'mode' => $mode ) + $input;
		}
		if ( array() === $clean ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unchanged' ) );
		}
		$notify    = ! empty( $common['notify'] );
		$force     = ! empty( $common['force'] );
		$report_id = max( 0, (int) ( $common['report_id'] ?? 0 ) );
		if ( $report_id > 0 ) {
			$report = Services::quiz_reports()->get( $report_id );
			if ( null === $report || (int) $report['attempt_id'] !== $attempt->id ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'report' ) );
			}
		}
		$rows = Transaction::run(
			function () use ( $attempt, $clean, $reason, $notify, $force, $report_id, $staff ): array {
				global $wpdb;
				$now = Transaction::now();
				Services::people()->lock( $attempt->user_id );
				$locked_row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt->id );
				if ( null === $locked_row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$locked = Attempt::from_row( $locked_row );
				if ( QuizMode::SURVEY === $locked->mode ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'survey' ) );
				}
				if ( ! in_array( $locked->status, array( AttemptStatus::GRADED, AttemptStatus::NEEDS_REVIEW ), true ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_submitted' ) );
				}
				$pinned  = Services::attempts()->pinned_locked( $locked->id );
				$written = array();
				foreach ( $clean as $question_id => $input ) {
					$change = self::change( $pinned[ $question_id ] ?? null, $question_id, $input, $force );
					if ( null === $change ) {
						continue;
					}
					$flags = (int) $pinned[ $question_id ]['flags'] | AttemptRepository::FLAG_CORRECTED;
					$json  = (string) wp_json_encode( (object) $change['response'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					Db::query( SqlPart::of( 'UPDATE %i SET response = %s, verdict = %d, points = ', Db::table( 'attempt_answers' ), $json, $change['verdict']->value )->add( self::nullable( $change['points'] ) )->add( SqlPart::of( ', graded_by = %d, graded_at = %s, flags = %d WHERE attempt_id = %d AND question_id = %d', $staff->user_id, $now, $flags, $locked->id, $question_id ) ) );
					$written[ $question_id ] = $change + array(
						'json'          => $json,
						'before_json'   => (string) wp_json_encode( (object) $pinned[ $question_id ]['response'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
						'before_verdict' => $pinned[ $question_id ]['verdict'],
						'before_points' => $pinned[ $question_id ]['points'],
					);
					$pinned[ $question_id ]['response']  = $change['response'];
					$pinned[ $question_id ]['verdict']   = $change['verdict'];
					$pinned[ $question_id ]['points']    = $change['points'];
					$pinned[ $question_id ]['flags']     = $flags;
					$pinned[ $question_id ]['graded_by'] = $staff->user_id;
					$pinned[ $question_id ]['graded_at'] = $now;
				}
				if ( array() === $written ) {
					return array();
				}
				$pending = false;
				foreach ( $pinned as $one ) {
					$pending = $pending || AnswerVerdict::PENDING === $one['verdict'];
				}
				$fields = array();
				if ( ! $pending ) {
					$totals = AttemptService::totals( $pinned );
					$result = AttemptRule::of( $locked )->result_of( $totals['score_pct'] );
					Db::query( 'UPDATE %i SET status = %d, result = %d, points = %f, max_points = %f, score_pct = %f, graded_at = COALESCE(graded_at, %s) WHERE id = %d', Db::table( 'attempts' ), AttemptStatus::GRADED->value, $result->value, $totals['points'], $totals['max'], $totals['score_pct'], $now, $locked->id );
					$fields = array(
						'status'     => AttemptStatus::GRADED->value,
						'result'     => $result->value,
						'points'     => $totals['points'],
						'max_points' => $totals['max'],
						'score_pct'  => $totals['score_pct'],
						'graded_at'  => null === $locked->graded_at ? $now : $locked->graded_at,
					);
				}
				$fresh  = Attempt::from_row( array_merge( $locked_row, $fields ) );
				$staffa = Actor::admin( $staff->user_id );
				$events = array();
				$ids    = array();
				foreach ( $written as $question_id => $change ) {
					Db::query(

							SqlPart::of( 'INSERT INTO %i (attempt_id, question_id, user_id, report_id, kind, reason, before_response, before_verdict, before_points, after_response, after_verdict, after_points, before_pct, after_pct, before_result, after_result, notified, corrected_by, corrected_at) VALUES (%d, %d, %d, %d, %d, %s, %s, %d, ', Db::table( 'answer_corrections' ), $locked->id, $question_id, $locked->user_id, $report_id, $change['mode'], $reason, $change['before_json'], $change['before_verdict']->value )->add( self::nullable( $change['before_points'] ) )->add( ', %s, %d, ', $change['json'], $change['verdict']->value )->add( self::nullable( $change['points'] ) )->add( ', ' )->add( self::nullable( $locked->score_pct ) )->add( ', ' )->add( self::nullable( $fresh->score_pct ) )->add( ', %d, %d, %d, %d, %s)', $locked->result->value, $fresh->result->value, $notify ? 1 : 0, $staff->user_id, $now )

					);
					$id       = Db::insert_id();
					$ids[]    = $id;
					$events[] = new Event( Verb::ANSWER_CORRECTED, $staffa, $locked->user_id, $locked->course_id, $locked->item_id, 0, $locked->cycle, $fresh->score_pct, $id );
				}
				if ( ! $pending && $fresh->result !== $locked->result && QuizResult::NONE !== $fresh->result ) {
					$events[] = new Event( QuizResult::PASSED === $fresh->result ? Verb::PASSED : Verb::FAILED, $staffa, $locked->user_id, $locked->course_id, $locked->item_id, 0, $locked->cycle, $fresh->score_pct, $locked->id );
				}
				Services::attempt_repo()->forget( $locked->id );
				Services::attempts()->item_effect( $fresh, Actor::system(), false, 0, $events );
				if ( $report_id > 0 ) {
					$text = '' !== $reason ? $reason : __( 'Your answer was corrected.', 'rooster-lms' );
					Services::quiz_reports()->answer( $report_id, $text, $staff->user_id, $notify );
				} elseif ( $notify && ! $fresh->withheld() ) {
					$org = Db::value( 'SELECT MIN(org_id) FROM %i WHERE user_id = %d AND course_id = %d AND revoked_at IS NULL', Db::table( 'grants' ), $locked->user_id, $locked->course_id );
					Services::notifier()->queue(
						NotificationKey::QUIZ_REGRADED,
						$locked->user_id,
						null === $org ? 0 : (int) $org,
						array(
							'attempt_ids' => array( $locked->id ),
							'unit_id'     => $locked->unit_id,
							'reason'      => 'regraded',
						),
						Actor::system()
					);
				}
				return Db::rows( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id', array_merge( array( Db::table( 'answer_corrections' ) ), $ids ) );
			}
		);
		Services::attempt_repo()->forget( $attempt->id );
		return $rows;
	}

	private static function change( ?array $answer, int $question_id, array $input, bool $force ): ?array {
		if ( null === $answer ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		$max    = (float) $answer['max'];
		$before = (array) $answer['response'];
		if ( self::MANUAL === $input['mode'] ) {
			$verdict = match ( (string) ( $input['verdict'] ?? '' ) ) {
				'correct' => AnswerVerdict::CORRECT,
				'partial' => AnswerVerdict::PARTIAL,
				'wrong' => AnswerVerdict::WRONG,
				default => null,
			};
			if ( null === $verdict ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'verdict' ) );
			}
			$raw_points = $input['points'] ?? null;
			if ( ! is_numeric( $raw_points ) || (float) $raw_points < 0.0 || (float) $raw_points > $max + 0.001 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'points' ) );
			}
			return array(
				'mode'     => self::MANUAL,
				'response' => $before,
				'verdict'  => $verdict,
				'points'   => round( (float) $raw_points, 2 ),
			);
		}
		if ( in_array( $answer['key']->type, array( QuestionType::ESSAY, QuestionType::RATING ), true ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'essay' ) );
		}
		$given = $input['response'] ?? array();
		$clean = ( new ResponseValidator() )->responses( array( $answer['uuid'] => $given ), array( $question_id => $answer ) )[ $question_id ] ?? array();
		$plain = array_diff_key( $before, array_flip( array( 'raw', 'imported', 'redecoded' ) ) );
		$clean = self::without_empty_gaps( $clean );
		$plain = self::without_empty_gaps( $plain );
		if ( ! $force && $clean == $plain ) { // phpcs:ignore Universal.Operators.StrictComparisonOperator.Found -- the same response (key order aside).
			return null;
		}
		$response = $clean;
		foreach ( array( 'raw', 'imported' ) as $keep ) {
			if ( isset( $before[ $keep ] ) ) {
				$response[ $keep ] = $before[ $keep ];
			}
		}
		$graded = Services::grader()->grade( $answer['key'], $max, $clean );
		return array(
			'mode'     => self::RESPONSE,
			'response' => $response,
			'verdict'  => $graded->verdict,
			'points'   => $graded->points,
		);
	}

	public static function may_correct( int $user_id, Attempt $a ): bool {
		return $user_id > 0 && Services::grade_access()->can_grade( $user_id, $a );
	}

	public function for_attempt( int $attempt_id ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE attempt_id = %d ORDER BY id /* outside-tx */', Db::table( 'answer_corrections' ), $attempt_id ) as $row ) {
			$out[ (int) $row['question_id'] ] = $row;
		}
		return $out;
	}

	private static function without_empty_gaps( array $response ): array {
		if ( isset( $response['g'] ) && is_array( $response['g'] ) ) {
			$response['g'] = array_filter( $response['g'], static fn( $t ): bool => '' !== (string) $t );
			if ( array() === $response['g'] ) {
				unset( $response['g'] );
			}
		}
		return $response;
	}

	private static function nullable( $value ): SqlPart {
		global $wpdb;
		return null === $value ? SqlPart::of( 'NULL' ) : SqlPart::of( '%f', (float) $value );
	}
}
