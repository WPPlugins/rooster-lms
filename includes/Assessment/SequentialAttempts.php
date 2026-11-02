<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Assessment\Selectors\FixedOrder;
use RoosterLMS\Core\Clock;
use RoosterLMS\Core\Settings;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class SequentialAttempts {

	public const GROWN_BASE = 30000;

	public const GROWN_STRIDE = 1000;

	private array $skill_uuids = array();

	public static function grace_ms( int $unit_id = 0 ): int {
		return max( 0, (int) apply_filters( 'rooster_lms_question_grace_ms', (int) Settings::get( 'question_grace_ms' ), $unit_id ) );
	}

	public function current( int $attempt_id, string $token, Actor $actor ): QuestionStep {
		$attempt = $this->guard( $attempt_id, $token, $actor );
		$done    = $this->transact(
			$attempt,
			function ( array $row, array $pinned, int $now_ms ) use ( $actor ): array {
				return $this->progress( $row, $pinned, $now_ms, $actor );
			}
		);
		return $this->finish_step( $done, $attempt );
	}

	public function answer( int $attempt_id, string $token, string $question_uuid, array $response, Actor $actor, array $measure = array(), int $confidence = 0, array $ext = array() ): QuestionStep {
		$attempt       = $this->guard( $attempt_id, $token, $actor );
		$question_uuid = strtolower( trim( $question_uuid ) );
		$value         = array_key_exists( 'value', $response ) && 1 === count( $response ) ? $response['value'] : $response;
		$done          = $this->transact(
			$attempt,
			function ( array $row, array $pinned, int $now_ms ) use ( $question_uuid, $value, $actor, $measure, $confidence, $ext ): array {
			$a = Attempt::from_row( $row );
				if ( AttemptStatus::OPEN !== $a->status ) {
					DomainError::raise( ErrorCode::ATTEMPT_CLOSED, array( 'status' => $a->status->slug() ) );
				}
				if ( $this->overdue( $a, $now_ms ) ) {
					return $this->close( $row, $pinned, true, $actor );
				}
				$question_id = null;
				foreach ( $pinned as $qid => $answer ) {
					if ( $answer['uuid'] === $question_uuid ) {
						$question_id = (int) $qid;
					}
				}
				if ( null === $question_id ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'unknown_uuid' ) );
				}
				$answer   = $pinned[ $question_id ];
				$can_back = $this->can_back( $a, $pinned );
				$clean    = Services::response_validator()->responses( array( $question_uuid => $value ), array( $question_id => $answer ) )[ $question_id ] ?? array();
				if ( null === $answer['shown_at'] || ( ! $can_back && $answer['seq'] !== $a->current_seq ) ) {
					if ( ! $can_back && self::is_final( $answer ) && $clean === $answer['response'] ) {
						return array(
							'row'    => $row,
							'pinned' => $pinned,
						);
					}
					DomainError::raise( self::is_final( $answer ) && ! $can_back ? ErrorCode::QUESTION_CLOSED : ErrorCode::NOT_CURRENT_QUESTION, array( 'reason' => self::is_final( $answer ) ? 'answered' : 'not_current' ) );
				}
				if ( self::is_final( $answer ) && ! $can_back ) {
					if ( $clean === $answer['response'] && 0 === ( $answer['flags'] & AttemptRepository::FLAG_TIMED_OUT ) ) {
						return array(
							'row'    => $row,
							'pinned' => $pinned,
						);
					}
					DomainError::raise( ErrorCode::QUESTION_CLOSED, array( 'reason' => 0 !== ( $answer['flags'] & AttemptRepository::FLAG_TIMED_OUT ) ? 'timed_out' : 'answered' ) );
				}
				$deadline = Clock::datetime_ms( $answer['deadline_at'] );
				$changes  = array();
				if ( null !== $deadline && $now_ms > $deadline + self::grace_ms( $a->unit_id ) ) {
					$pinned[ $question_id ] = self::timed_out( $answer );
					$changes[]              = $question_id;
					$item                   = self::timeout_fact( $a, $question_id, $pinned[ $question_id ], $now_ms );
					self::record_facts( $a, array( $item ) );
					$out = array(
						'row'    => $row,
						'pinned' => $pinned,
						'error'  => 'late',
					);
					if ( ! $can_back && null === FixedOrder::after( $pinned, $answer['seq'] ) ) {
						$grown = $this->past_deadline( $a, $now_ms ) ? null : $this->grow( $a, $pinned, $item );
						if ( null === $grown ) {
							return array_merge( $this->close( $row, $pinned, false, $actor ), array_diff_key( $out, array_flip( array( 'row', 'pinned' ) ) ) );
						}
						$pinned = $this->serve( $a->id, $grown['pinned'], $grown['question_id'], $now_ms, $changes, false, $grown['context'] );
						$this->write( $a->id, $pinned, $changes );
						return array_merge(
							$out,
							array(
								'row'    => $this->set_current( $row, $pinned[ $grown['question_id'] ]['seq'] ),
								'pinned' => $pinned,
							)
						);
					}
					$this->write( $a->id, $pinned, $changes );
					return $out;
				}
				if ( ( ! empty( $answer['required'] ) || Services::quizzes()->settings( $a->unit_id )->require_all ) && ! Requirement::answered( $clean ) ) {
					DomainError::raise(
						ErrorCode::INVALID,
						array(
							'reason'         => 'required',
							'questions'      => array( (int) $answer['seq'] ),
							'question_uuids' => array( $question_uuid ),
						)
					);
				}
				$shown                 = Clock::datetime_ms( $answer['shown_at'] ) ?? $now_ms;
				$visit                 = max( 0, $now_ms - $shown );
				$spent                 = $visit + ( $can_back ? (int) $answer['response_ms'] : 0 );
				$answer['response']    = $clean;
				$answer['answered_at'] = Clock::ms_datetime( $now_ms );
				$answer['response_ms'] = $spent;
				$answer['shown_at']    = $can_back ? Clock::ms_datetime( $now_ms ) : $answer['shown_at'];
				$m                        = self::measures( $measure, $confidence, $visit );
				$again                    = $can_back && null !== ( $pinned[ $question_id ]['answered_at'] ?? null );
				$answer['hidden_ms']      = null === $m['hidden_ms'] ? ( $again ? $answer['hidden_ms'] : null ) : min( $spent, $m['hidden_ms'] + ( $again ? (int) $answer['hidden_ms'] : 0 ) );
				$answer['first_input_ms'] = $m['first_input_ms'];
				$answer['last_change_ms'] = $m['last_change_ms'];
				$answer['changes']        = min( self::CHANGES_MAX, $m['changes'] + ( $again ? (int) $answer['changes'] : 0 ) );
				$answer['confidence']     = $m['confidence'];
				$flags                    = (int) $answer['flags'] & ~AttemptRepository::FLAG_BLANK;
				if ( $m['help'] && self::has_help( $answer ) ) {
					$flags |= AttemptRepository::FLAG_HELP;
				}
				if ( ! Requirement::answered( $clean ) ) {
					$flags |= AttemptRepository::FLAG_BLANK;
				}
				$answer['flags'] = $flags;
				apply_filters( 'rooster_lms_answer_ext', $ext, $a, $question_id );
				$graded            = $this->grade( $a, $answer );
				$feedback          = null;
				$answer['verdict'] = AnswerVerdict::PENDING;
				$answer['points']  = null;
				if ( Disclosure::AFTER_EACH_QUESTION === $a->disclosure ) {
					$answer['verdict'] = $graded->verdict;
					$answer['points']  = $graded->points;
					$feedback          = $question_id;
				}
				$pinned[ $question_id ] = $answer;
				$changes[]              = $question_id;
				$item = self::fact_item( $question_id, $answer, $graded, (string) $answer['answered_at'] );
				self::record_facts( $a, array( $item ) );
				$next    = FixedOrder::after( $pinned, $answer['seq'] );
				$context = array();
				if ( null === $next && ! $can_back && ! $this->past_deadline( $a, $now_ms ) ) {
					$grown = $this->grow( $a, $pinned, $item );
					if ( null !== $grown ) {
						$pinned  = $grown['pinned'];
						$next    = $grown['question_id'];
						$context = $grown['context'];
					}
				}
				if ( null === $next ) {
					if ( ! $can_back ) {
						return array_merge(
							$this->close( $row, $pinned, false, $actor ),
							array( 'feedback' => $feedback )
						);
					}
					$this->write( $a->id, $pinned, $changes );
					return array(
						'row'      => $row,
						'pinned'   => $pinned,
						'feedback' => $feedback,
					);
				}
				$pinned = $this->serve( $a->id, $pinned, $next, $now_ms, $changes, $can_back, $context );
				$this->write( $a->id, $pinned, $changes );
				$row = $this->set_current( $row, $pinned[ $next ]['seq'] );
				return array(
					'row'      => $row,
					'pinned'   => $pinned,
					'feedback' => $feedback,
				);
			}
		);
		$step          = $this->finish_step( $done, $attempt );
		if ( 'late' === ( $done['error'] ?? '' ) ) {
			DomainError::raise(
				ErrorCode::QUESTION_CLOSED,
				array(
					'reason' => 'late',
					'done'   => $step->done,
				)
			);
		}
		return $step;
	}

	public function move( int $attempt_id, string $token, int $seq, Actor $actor ): QuestionStep {
		$attempt = $this->guard( $attempt_id, $token, $actor );
		$done    = $this->transact(
			$attempt,
			function ( array $row, array $pinned, int $now_ms ) use ( $seq, $actor ): array {
				$a = Attempt::from_row( $row );
				if ( AttemptStatus::OPEN !== $a->status ) {
					DomainError::raise( ErrorCode::ATTEMPT_CLOSED, array( 'status' => $a->status->slug() ) );
				}
				if ( $this->overdue( $a, $now_ms ) ) {
					return $this->close( $row, $pinned, true, $actor );
				}
				if ( ! $this->can_back( $a, $pinned ) ) {
					DomainError::raise( ErrorCode::QUESTION_CLOSED, array( 'reason' => 'forward_only' ) );
				}
				$target = self::seq_question( $pinned, $seq );
				$served = 0;
				foreach ( $pinned as $answer ) {
					if ( null !== $answer['shown_at'] ) {
						$served = max( $served, $answer['seq'] );
					}
				}
				if ( null === $target || $seq > $served + 1 ) {
					DomainError::raise( ErrorCode::NOT_CURRENT_QUESTION, array( 'reason' => 'not_served' ) );
				}
				if ( $seq === $a->current_seq ) {
					return array(
						'row'    => $row,
						'pinned' => $pinned,
					);
				}
				$changes = array();
				$current = self::seq_question( $pinned, $a->current_seq );
				if ( null !== $current && null !== $pinned[ $current ]['shown_at'] ) {
					$shown                             = Clock::datetime_ms( $pinned[ $current ]['shown_at'] ) ?? $now_ms;
					$pinned[ $current ]['response_ms'] = (int) $pinned[ $current ]['response_ms'] + max( 0, $now_ms - $shown );
					$pinned[ $current ]['shown_at']    = Clock::ms_datetime( $now_ms );
					$changes[]                         = $current;
				}
				$pinned = $this->serve( $a->id, $pinned, $target, $now_ms, $changes, true );
				$this->write( $a->id, $pinned, $changes );
				return array(
					'row'    => $this->set_current( $row, $seq ),
					'pinned' => $pinned,
				);
			}
		);
		return $this->finish_step( $done, $attempt );
	}

	public function step_for( Attempt $a, string $lang = '', ?array $feedback = null, ?array $pinned = null ): QuestionStep {
		$lang    = '' !== $a->lang ? $a->lang : $lang;
		$answers = $pinned ?? Services::attempt_repo()->answers( $a->id );
		$total   = count( $answers );
		$map     = array();
		foreach ( $answers as $question_id => $answer ) {
			$map[ (int) $answer['seq'] ] = (int) $question_id;
		}
		$answered = array();
		foreach ( $answers as $answer ) {
			if ( null !== $answer['shown_at'] ) {
				$answered[ (int) $answer['seq'] ] = self::is_final( $answer );
			}
		}
		ksort( $answered );
		$done     = AttemptStatus::OPEN !== $a->status;
		$can_back = ! $done && $this->can_back( $a, $answers );
		$current  = $map[ $a->current_seq ] ?? null;
		$question = null;
		$left     = null;
		$limit    = 0;
		if ( ! $done && null !== $current ) {
			$answer = $answers[ $current ];
			$limit  = (int) $answer['limit_ms'];
			$views  = Services::quiz_repo()->view( $a->unit_id, $lang, $a->token, array( $current ), array( $current => AttemptRepository::shown( $answer ) ) )->questions;
			$question = null !== $answer['shown_at'] ? ( $views[0] ?? null ) : null;
			$deadline = Clock::datetime_ms( $answer['deadline_at'] );
			if ( null !== $deadline && ! self::is_final( $answer ) ) {
				$left = max( 0, $deadline - Clock::milliseconds() );
			}
		}
		if ( ! $done ) {
			$total += $this->open_capacity( $a, $answers );
		}
		return new QuestionStep( $a, $done ? $total : max( 1, $a->current_seq ), $total, $question, $left, $limit, $can_back, $done, $feedback, $a->release_at, $answered );
	}

	public function open_capacity( Attempt $a, array $answers ): int {
		if ( Delivery::SEQUENTIAL !== $a->delivery ) {
			return 0;
		}
		$draws = Services::banks()->adaptive( $a->unit_id );
		if ( array() === $draws ) {
			return 0;
		}
		$state = self::draw_state( $answers );
		$open  = 0;
		foreach ( $draws as $d ) {
			if ( $d['position'] >= $state['current'] ) {
				$open += max( 0, $d['count'] - ( $state['counts'][ $d['position'] ] ?? 0 ) );
			}
		}
		return $open;
	}

	public static function draw_state( array $answers ): array {
		$current = 0;
		$counts  = array();
		$max     = 0;
		foreach ( $answers as $answer ) {
			$max   = max( $max, (int) ( $answer['seq'] ?? 0 ) );
			$grown = self::grown_of( (int) ( $answer['position'] ?? 0 ) );
			if ( null !== $grown ) {
				$counts[ $grown['draw'] ] = ( $counts[ $grown['draw'] ] ?? 0 ) + 1;
				$current                  = max( $current, $grown['draw'] );
			}
		}
		return array(
			'current' => $current,
			'counts'  => $counts,
			'max_seq' => $max,
		);
	}

	public static function grown_of( int $position ): ?array {
		if ( $position < self::GROWN_BASE + self::GROWN_STRIDE ) {
			return null;
		}
		return array(
			'draw' => intdiv( $position - self::GROWN_BASE, self::GROWN_STRIDE ),
			'n'    => ( $position - self::GROWN_BASE ) % self::GROWN_STRIDE,
		);
	}

	public static function grown_position( int $draw_position, int $n ): int {
		return self::GROWN_BASE + $draw_position * self::GROWN_STRIDE + $n;
	}

	public static function selection_of( Attempt $a, array $answer ): string {
		if ( null !== self::grown_of( (int) ( $answer['position'] ?? 0 ) ) ) {
			return AnswerFact::SELECTION_ADAPTIVE;
		}
		$unit = (int) ( $answer['question_unit'] ?? 0 );
		return $unit > 0 && $unit !== $a->unit_id ? AnswerFact::SELECTION_RANDOM : AnswerFact::SELECTION_FIXED;
	}

	public function first_question( Attempt $a, int $now_ms ): ?array {
		$grown = $this->grow( $a, array(), null );
		if ( null === $grown ) {
			return null;
		}
		$answer                = $grown['pinned'][ $grown['question_id'] ];
		$answer['shown_at']    = Clock::ms_datetime( $now_ms );
		$answer['deadline_at'] = $answer['limit_ms'] > 0 ? Clock::ms_datetime( $now_ms + (int) $answer['limit_ms'] ) : null;
		return array(
			'question_id' => $grown['question_id'],
			'answer'      => $answer,
			'context'     => $grown['context'],
		);
	}

	private function grow( Attempt $a, array $pinned, ?array $item ): ?array {
		if ( Delivery::SEQUENTIAL !== $a->delivery ) {
			return null;
		}
		$draws = Services::banks()->adaptive( $a->unit_id );
		if ( array() === $draws ) {
			return null;
		}
		$state  = self::draw_state( $pinned );
		$last   = null === $item ? null : self::fact( $a, $item, $this->skill_uuid_now( (int) ( $item['answer']['eff_skill_id'] ?? 0 ) ) );
		$served = self::served_answers( $pinned );
		foreach ( $draws as $d ) {
			$n = $state['counts'][ $d['position'] ] ?? 0;
			if ( $d['position'] < $state['current'] || $n >= $d['count'] ) {
				continue;
			}
			$choice = $this->choose( $a, $d + array( 'served' => $n ), $served, $last, $pinned );
			if ( null === $choice ) {
				continue;
			}
			$q       = $choice['question'];
			$version = Services::quiz_repo()->versions( array( $q['version_id'] ) )[ $q['version_id'] ] ?? null;
			if ( null === $version ) {
				continue;
			}
			$policy              = Services::policy_resolver()->for_scope( $a->item_id, $a->org_id, $a->cohort_id );
			$question            = (int) $q['id'];
			$pinned[ $question ] = array(
				'version_id'       => (int) $q['version_id'],
				'shown_version_id' => (int) $q['version_id'],
				'key'              => $version['key'],
				'max'              => AttemptService::weighted_max( $version['key'], (float) $version['points'], (int) $q['unit_id'] ),
				'uuid'             => (string) $q['uuid'],
				'response'         => array(),
				'verdict'          => AnswerVerdict::PENDING,
				'points'           => null,
				'graded_by'        => 0,
				'graded_at'        => null,
				'feedback'         => null,
				'position'         => self::grown_position( $d['position'], $n + 1 ),
				'flags'            => QuizMode::SURVEY === $a->mode ? AttemptRepository::FLAG_SURVEY : 0,
				'imported'         => false,
				'seq'              => $state['max_seq'] + 1,
				'limit_ms'         => $policy->limit_ms_at( $q['time_limit'] ?? null, $q['type'], $a->time_factor ),
				'shown_at'         => null,
				'deadline_at'      => null,
				'answered_at'      => null,
				'response_ms'      => null,
				'required'         => ! empty( $q['required'] ),
				'hidden_ms'        => null,
				'first_input_ms'   => null,
				'last_change_ms'   => null,
				'changes'          => 0,
				'confidence'       => 0,
				'global_uuid'      => '',
				'origin_uuid'      => null,
				'calib_epoch'      => 1,
				'eff_skill_id'     => 0,
				'question_unit'    => (int) $q['unit_id'],
			);
			return array(
				'pinned'      => $pinned,
				'question_id' => $question,
				'context'     => $choice['context'],
			);
		}
		return null;
	}

	private function choose( Attempt $a, array $draw, array $served, ?AnswerFact $last, array $pinned ): ?array {
		$default = new Selectors\RandomInScope();
		$selector = apply_filters( 'rooster_lms_next_question_selector', $default, $a, $draw );
		if ( ! $selector instanceof NextQuestion ) {
			$selector = $default;
		}
		$choice   = $selector->next( $a, $draw, $served, $last );
		$question = is_array( $choice ) && is_numeric( $choice['question_id'] ?? null ) ? (int) $choice['question_id'] : 0;
		if ( $question <= 0 || isset( $pinned[ $question ] ) ) {
			return null;
		}
		foreach ( Services::quiz_repo()->questions( (int) $draw['bank_unit_id'] ) as $q ) {
			if ( $q['id'] !== $question ) {
				continue;
			}
			if ( null !== $draw['category_id'] && $draw['category_id'] > 0 && (int) ( $q['category'] ?? 0 ) !== (int) $draw['category_id'] ) {
				return null;
			}
			return array(
				'question' => $q,
				'context'  => is_array( $choice['context'] ?? null ) ? $choice['context'] : array(),
			);
		}
		return null;
	}

	private static function served_answers( array $pinned ): array {
		$out = array();
		foreach ( AttemptService::answers_of( $pinned ) as $question_id => $answer ) {
			if ( null !== $answer['shown_at'] ) {
				$out[ $question_id ] = array( 'question_id' => $question_id ) + $answer;
			}
		}
		uasort( $out, static fn( array $x, array $y ): int => $x['seq'] <=> $y['seq'] );
		return $out;
	}

	private function skill_uuid_now( int $skill_id ): ?string {
		if ( $skill_id <= 0 ) {
			return null;
		}
		if ( array_key_exists( $skill_id, $this->skill_uuids ) ) {
			return $this->skill_uuids[ $skill_id ];
		}
		$skill = Services::skill_repo()->get( $skill_id );
		return null === $skill ? null : $skill->uuid;
	}

	public static function served( int $attempt_id, int $question_id, int $seq, array $context ): void {
		Transaction::after_commit(
			static function () use ( $attempt_id, $question_id, $seq, $context ): void {
				do_action( 'rooster_lms_question_served', $attempt_id, $question_id, $seq, $context );
			}
		);
	}

	private function guard( int $attempt_id, string $token, Actor $actor ): Attempt {
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $actor->is_learner() || $actor->user_id !== $attempt->user_id ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		if ( ! hash_equals( $attempt->token, $token ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN, array( 'reason' => 'token' ) );
		}
		if ( Delivery::SEQUENTIAL !== $attempt->delivery ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_sequential' ) );
		}
		Services::quizzes()->settings( $attempt->unit_id );
		return $attempt;
	}

	private function transact( Attempt $attempt, callable $work ): array {
		$done = Transaction::run(
			function () use ( $attempt, $work ): array {
			Services::people()->lock( $attempt->user_id );
				$rows = Db::rows( 'SELECT a.*, aa.question_id AS aa_question_id, aa.version_id AS aa_version_id, aa.shown_version_id AS aa_shown_version_id, aa.response AS aa_response, aa.verdict AS aa_verdict, aa.points AS aa_points, aa.graded_by AS aa_graded_by, aa.graded_at AS aa_graded_at, aa.feedback AS aa_feedback, aa.position AS aa_position, aa.flags AS aa_flags, aa.seq AS aa_seq, aa.limit_ms AS aa_limit_ms, aa.shown_at AS aa_shown_at, aa.deadline_at AS aa_deadline_at, aa.answered_at AS aa_answered_at, aa.response_ms AS aa_response_ms, aa.hidden_ms AS aa_hidden_ms, aa.first_input_ms AS aa_first_input_ms, aa.last_change_ms AS aa_last_change_ms, aa.changes AS aa_changes, aa.confidence AS aa_confidence, q.uuid AS aa_uuid, q.is_required AS aa_is_required, q.global_uuid AS aa_global_uuid, q.origin_uuid AS aa_origin_uuid, q.calib_epoch AS aa_calib_epoch, q.eff_skill_id AS aa_eff_skill_id, q.unit_id AS aa_question_unit_id FROM %i a JOIN %i aa ON aa.attempt_id = a.id JOIN %i q ON q.id = aa.question_id WHERE a.id = %d ORDER BY aa.question_id FOR UPDATE', Db::table( 'attempts' ), Db::table( 'attempt_answers' ), Db::table( 'questions' ), $attempt->id );
				if ( array() === $rows ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$row     = array();
				$answers = array();
				foreach ( $rows as $r ) {
					$answer = array();
					foreach ( $r as $column => $value ) {
						if ( str_starts_with( (string) $column, 'aa_' ) ) {
							$answer[ substr( (string) $column, 3 ) ] = $value;
						} elseif ( array() === $answers ) {
							$row[ $column ] = $value;
						}
					}
					$answers[] = $answer;
				}
				$pinned = Services::attempts()->pinned_rows( $answers );
				$result = $work( $row, $pinned, Clock::milliseconds() );
				if ( isset( $result['row'], $result['pinned'] ) ) {
					Services::attempt_repo()->prime( Attempt::from_row( $result['row'] ), AttemptService::answers_of( $result['pinned'] ) );
				}
				return $result;
			}
		);
		return (array) $done;
	}

	private function progress( array $row, array $pinned, int $now_ms, Actor $actor ): array {
		$a = Attempt::from_row( $row );
		if ( AttemptStatus::OPEN !== $a->status ) {
			return array(
				'row'    => $row,
				'pinned' => $pinned,
			);
		}
		if ( $this->overdue( $a, $now_ms ) ) {
			return $this->close( $row, $pinned, true, $actor );
		}
		$current = self::seq_question( $pinned, $a->current_seq );
		if ( null === $current ) {
			return array(
				'row'    => $row,
				'pinned' => $pinned,
			);
		}
		$answer   = $pinned[ $current ];
		$deadline = Clock::datetime_ms( $answer['deadline_at'] );
		$changes  = array();
		$can_back = $this->can_back( $a, $pinned );
		$item     = null;
		if ( null === $answer['shown_at'] ) {
			if ( $this->past_deadline( $a, $now_ms ) ) {
				return $this->close( $row, $pinned, true, $actor );
			}
			$pinned = $this->serve( $a->id, $pinned, $current, $now_ms, $changes, $can_back );
		} elseif ( ! self::is_final( $answer ) && null !== $deadline && $now_ms > $deadline + self::grace_ms( $a->unit_id ) ) {
			$pinned[ $current ] = self::timed_out( $answer );
			$changes[]          = $current;
			$item = self::timeout_fact( $a, $current, $pinned[ $current ], $now_ms );
			self::record_facts( $a, array( $item ) );
		}
		if ( self::is_final( $pinned[ $current ] ) && ! $can_back ) {
			$next    = FixedOrder::after( $pinned, (int) $pinned[ $current ]['seq'] );
			$context = array();
			if ( null === $next ) {
				$grown = $this->past_deadline( $a, $now_ms ) ? null : $this->grow( $a, $pinned, $item );
				if ( null === $grown ) {
					return $this->close( $row, $pinned, false, $actor );
				}
				$pinned  = $grown['pinned'];
				$next    = $grown['question_id'];
				$context = $grown['context'];
			} elseif ( $this->past_deadline( $a, $now_ms ) ) {
				return $this->close( $row, $pinned, true, $actor );
			}
			$pinned = $this->serve( $a->id, $pinned, $next, $now_ms, $changes, false, $context );
			$row    = $this->set_current( $row, $pinned[ $next ]['seq'] );
		}
		$this->write( $a->id, $pinned, $changes );
		return array(
			'row'    => $row,
			'pinned' => $pinned,
		);
	}

	private function serve( int $attempt_id, array $pinned, int $question_id, int $now_ms, array &$changes, bool $revisit, array $context = array() ): array {
		$answer = $pinned[ $question_id ];
		if ( null === $answer['shown_at'] ) {
			$answer['shown_at']    = Clock::ms_datetime( $now_ms );
			$answer['deadline_at'] = $answer['limit_ms'] > 0 ? Clock::ms_datetime( $now_ms + (int) $answer['limit_ms'] ) : null;
			self::served( $attempt_id, $question_id, (int) $answer['seq'], $context );
		} elseif ( $revisit ) {
			$answer['shown_at'] = Clock::ms_datetime( $now_ms );
		} else {
			return $pinned;
		}
		$pinned[ $question_id ] = $answer;
		$changes[]              = $question_id;
		return $pinned;
	}

	private function write( int $attempt_id, array $pinned, array $changes ): void {
		global $wpdb;
		$changes = array_values( array_unique( array_map( 'intval', $changes ) ) );
		if ( array() === $changes ) {
			return;
		}
		$values = array();
		foreach ( $changes as $question_id ) {
			$a        = $pinned[ $question_id ];
			$json     = (string) wp_json_encode( (object) $a['response'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$values[] = SqlPart::of( '(%d, %d, %d, %s, %d, ', $attempt_id, $question_id, (int) $a['version_id'], $json, $a['verdict']->value )->add( null === $a['points'] ? SqlPart::of( 'NULL' ) : SqlPart::of( '%f', (float) $a['points'] ) )->add( ', ' )->add( SqlPart::of( '%d, ', (int) $a['flags'] ) )->add( self::nullable( $a['shown_at'] ) )->add( ', ' )->add( self::nullable( $a['deadline_at'] ) )->add( ', ' )->add( self::nullable( $a['answered_at'] ) )->add( ', ' )->add( self::nullable_int( $a['response_ms'] ) )->add( ', ' )->add( self::measure_values( $a ) )->add( SqlPart::of( ', %d, %d, %d)', (int) ( $a['position'] ?? 0 ), (int) ( $a['seq'] ?? 0 ), (int) ( $a['limit_ms'] ?? 0 ) ) );
		}
		Db::query(
			SqlPart::of( 'INSERT INTO %i (attempt_id, question_id, version_id, response, verdict, points, flags, shown_at, deadline_at, answered_at, response_ms, ' . self::MEASURE_COLUMNS . ', position, seq, limit_ms) VALUES ', Db::table( 'attempt_answers' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE response = VALUES(response), verdict = VALUES(verdict), points = VALUES(points), flags = VALUES(flags), shown_at = VALUES(shown_at), deadline_at = VALUES(deadline_at), answered_at = VALUES(answered_at), response_ms = VALUES(response_ms), ' . self::MEASURE_UPDATE )
		);
	}

	public const MEASURE_COLUMNS = 'hidden_ms, first_input_ms, last_change_ms, changes, confidence';

	public const MEASURE_UPDATE = 'hidden_ms = VALUES(hidden_ms), first_input_ms = VALUES(first_input_ms), last_change_ms = VALUES(last_change_ms), changes = VALUES(changes), confidence = VALUES(confidence)';

	public const CHANGES_MAX = 255;

	public static function measure_values( array $answer ): SqlPart {
		return self::nullable_int( $answer['hidden_ms'] ?? null )->add( ', ' )->add( self::nullable_int( $answer['first_input_ms'] ?? null ) )->add( ', ' )->add( self::nullable_int( $answer['last_change_ms'] ?? null ) )->add( SqlPart::of( ', %d, %d', (int) ( $answer['changes'] ?? 0 ), (int) ( $answer['confidence'] ?? 0 ) ) );
	}

	public static function measures( array $measure, int $confidence, int $visit_ms ): array {
		$visit = max( 0, $visit_ms );
		$ms    = static function ( $value, int $min ) use ( $visit ): ?int {
			if ( null === $value || ! is_numeric( $value ) ) {
				return null;
			}
			return (int) max( $min, min( $visit, (int) round( (float) $value ) ) );
		};
		$first = $ms( $measure['first_input_ms'] ?? null, 0 );
		return array(
			'hidden_ms'      => $ms( $measure['hidden_ms'] ?? null, 0 ),
			'first_input_ms' => $first,
			'last_change_ms' => $ms( $measure['last_change_ms'] ?? null, $first ?? 0 ),
			'changes'        => is_numeric( $measure['changes'] ?? null ) ? max( 0, min( self::CHANGES_MAX, (int) $measure['changes'] ) ) : 0,
			'confidence'     => max( AnswerFact::CONFIDENCE_NOT_ASKED, min( AnswerFact::CONFIDENCE_SURE, $confidence ) ),
			'help'           => true === ( $measure['help'] ?? false ),
			'blank'          => true === ( $measure['blank'] ?? false ),
		);
	}

	private static function has_help( array $answer ): bool {
		$version = AttemptRepository::shown( $answer );
		$display = Services::snapshots()->home( array( $version ) )[ $version ] ?? null;
		if ( null === $display ) {
			return false;
		}
		return '' !== trim( wp_strip_all_tags( $display->explanation ) ) || '' !== trim( (string) ( $display->meta['hint'] ?? '' ) );
	}

	private function set_current( array $row, int $seq ): array {
		if ( (int) $row['current_seq'] !== $seq ) {
			Db::query( 'UPDATE %i SET current_seq = %d WHERE id = %d', Db::table( 'attempts' ), $seq, (int) $row['id'] );
			$row['current_seq'] = $seq;
		}
		return $row;
	}

	private function close( array $row, array $pinned, bool $timeout, Actor $actor ): array {
		$done = Services::attempts()->close_locked( $row, $pinned, $timeout, $actor, Transaction::now() );
		return array(
			'finished' => $done['attempt'],
			'item'     => $done['item'],
			'course'   => $done['course'],
		);
	}

	private function finish_step( array $done, Attempt $attempt ): QuestionStep {
		$feedback = null;
		if ( isset( $done['feedback'] ) && is_int( $done['feedback'] ) ) {
			$feedback = $this->feedback( $attempt, $done['feedback'] );
		}
		if ( isset( $done['finished'] ) && $done['finished'] instanceof Attempt ) {
			return $this->step_for( $done['finished'], '', $feedback );
		}
		$fresh = isset( $done['row'] ) ? Attempt::from_row( $done['row'] ) : ( Services::attempt_repo()->get( $attempt->id ) ?? $attempt );
		return $this->step_for( $fresh, '', $feedback, isset( $done['pinned'] ) ? AttemptService::answers_of( $done['pinned'] ) : null );
	}

	private function feedback( Attempt $a, int $question_id ): ?array {
		$answer = Services::attempt_repo()->answers( $a->id )[ $question_id ] ?? null;
		if ( null === $answer || ! self::is_final( $answer ) ) {
			return null;
		}
		$version = Services::quiz_repo()->versions( array( (int) $answer['version_id'] ) )[ (int) $answer['version_id'] ] ?? null;
		$display = Services::quiz_repo()->displays( $a->unit_id, array( $question_id => AttemptRepository::shown( $answer ) ), $a->lang )[ $question_id ] ?? null;
		$uuid    = '';
		foreach ( Services::quiz_repo()->questions( $a->unit_id, false ) as $q ) {
			if ( $q['id'] === $question_id ) {
				$uuid = $q['uuid'];
			}
		}
		return array(
			'question'    => $uuid,
			'verdict'     => $answer['verdict']->slug(),
			'points'      => $answer['points'],
			'max'         => null === $version ? null : (float) $version['points'],
			'correct'     => null === $version ? null : ReviewRenderer::public_key( $version['key'] ),
			'explanation' => null === $display ? '' : wp_kses_post( $display->explanation ),
		);
	}

	private function grade( Attempt $a, array $answer ): GradeResult {
		return self::grade_of( $a, $answer );
	}

	private static function grade_of( Attempt $a, array $answer ): GradeResult {
		if ( ! $a->mode->scores() ) {
			return new GradeResult( AnswerVerdict::RECORDED, null, (float) $answer['max'] );
		}
		return Services::grader()->grade( $answer['key'], (float) $answer['max'], (array) $answer['response'] );
	}

	private function can_back( Attempt $a, array $pinned ): bool {
		if ( Delivery::SEQUENTIAL !== $a->delivery || Disclosure::AFTER_EACH_QUESTION === $a->disclosure ) {
			return false;
		}
		foreach ( $pinned as $answer ) {
			if ( (int) $answer['limit_ms'] > 0 ) {
				return false;
			}
		}
		return Services::policy_resolver()->for_scope( $a->item_id, $a->org_id, $a->cohort_id )->allow_back;
	}

	private function overdue( Attempt $a, int $now_ms ): bool {
		if ( null === $a->deadline_at ) {
			return false;
		}
		return $now_ms > ( (int) strtotime( $a->deadline_at . ' UTC' ) + AttemptService::grace( $a->unit_id ) ) * 1000;
	}

	private function past_deadline( Attempt $a, int $now_ms ): bool {
		return null !== $a->deadline_at && $now_ms > (int) strtotime( $a->deadline_at . ' UTC' ) * 1000;
	}

	public static function record_facts( Attempt $a, array $items ): void {
		if ( array() === $items ) {
			return;
		}
		Transaction::after_commit(
			static function () use ( $a, $items ): void {
				if ( ! has_action( 'rooster_lms_answer_recorded' ) ) {
					return;
				}
				$uuids = Services::sequential()->skill_uuids( array_map( static fn( array $item ): int => (int) ( $item['answer']['eff_skill_id'] ?? 0 ), $items ) );
				foreach ( $items as $item ) {
					$fact = self::fact( $a, $item, $uuids[ (int) ( $item['answer']['eff_skill_id'] ?? 0 ) ] ?? null );
					do_action( 'rooster_lms_answer_recorded', $fact );
				}
			}
		);
	}

	public static function fact_item( int $question_id, array $answer, GradeResult $graded, string $answered_at ): array {
		return array(
			'question_id' => $question_id,
			'answer'      => $answer,
			'verdict'     => $graded->verdict,
			'points'      => $graded->points,
			'answered_at' => $answered_at,
		);
	}

	public static function timeout_fact( Attempt $a, int $question_id, array $answer, int $now_ms ): array {
		$at = Clock::datetime_ms( $answer['deadline_at'] ?? null ) ?? Clock::datetime_ms( $a->deadline_at ) ?? $now_ms;
		return self::fact_item( $question_id, $answer, self::grade_of( $a, $answer ), Clock::ms_datetime( min( $at, $now_ms ) ) );
	}

	private static function fact( Attempt $a, array $item, ?string $skill_uuid ): AnswerFact {
		$answer = $item['answer'];
		$max    = (float) ( $answer['max'] ?? 0.0 );
		$points = null === $item['points'] ? null : (float) $item['points'];
		$global = (string) ( $answer['global_uuid'] ?? '' );
		return new AnswerFact(
			$a->id,
			$a->user_id,
			$a->item_id,
			$a->unit_id,
			$a->course_id,
			$a->org_id,
			$a->cohort_id,
			$a->cycle,
			$a->attempt_no,
			(int) $item['question_id'],
			'' !== $global ? $global : (string) ( $answer['uuid'] ?? '' ),
			Lineage::from_row( $answer ),
			(int) $answer['version_id'],
			max( 1, (int) ( $answer['calib_epoch'] ?? 1 ) ),
			(int) ( $answer['eff_skill_id'] ?? 0 ),
			$skill_uuid,
			(int) ( $answer['seq'] ?? 0 ),
			$answer['key']->type,
			$item['verdict'],
			$points,
			$max,
			null === $points || $max <= 0.0 ? null : max( 0.0, min( 1.0, $points / $max ) ),
			(array) $answer['response'],
			(int) ( $answer['response_ms'] ?? 0 ),
			isset( $answer['hidden_ms'] ) ? (int) $answer['hidden_ms'] : null,
			isset( $answer['first_input_ms'] ) ? (int) $answer['first_input_ms'] : null,
			isset( $answer['last_change_ms'] ) ? (int) $answer['last_change_ms'] : null,
			(int) ( $answer['changes'] ?? 0 ),
			(int) ( $answer['confidence'] ?? 0 ),
			(int) ( $answer['flags'] ?? 0 ),
			(int) ( $answer['limit_ms'] ?? 0 ),
			$a->mode,
			$a->delivery,
			$a->disclosure,
			$a->lang,
			$a->device,
			(string) $item['answered_at'],
			self::selection_of( $a, $answer ),
			array()
		);
	}

	public function skill_uuids( array $ids ): array {
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$miss = array_values( array_diff( $ids, array_keys( $this->skill_uuids ) ) );
		if ( array() !== $miss ) {
			foreach ( $miss as $id ) {
				$this->skill_uuids[ $id ] = null;
			}
			foreach ( Db::rows( 'SELECT id, uuid FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $miss ), '%d' ) ) . ') /* outside-tx */', array_merge( array( Db::table( 'skills' ) ), $miss ) ) as $row ) {
				$this->skill_uuids[ (int) $row['id'] ] = (string) $row['uuid'];
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( null !== $this->skill_uuids[ $id ] ) {
				$out[ $id ] = (string) $this->skill_uuids[ $id ];
			}
		}
		return $out;
	}

	private static function is_final( array $answer ): bool {
		return null !== $answer['answered_at'] || 0 !== ( (int) $answer['flags'] & AttemptRepository::FLAG_TIMED_OUT );
	}

	private static function timed_out( array $answer ): array {
		$answer['flags']          = ( (int) $answer['flags'] | AttemptRepository::FLAG_TIMED_OUT ) & ~( AttemptRepository::FLAG_HELP | AttemptRepository::FLAG_BLANK );
		$answer['response']       = array();
		$answer['response_ms']    = (int) $answer['limit_ms'];
		$answer['answered_at']    = null;
		$answer['hidden_ms']      = null;
		$answer['first_input_ms'] = null;
		$answer['last_change_ms'] = null;
		$answer['changes']        = 0;
		$answer['confidence']     = 0;
		return $answer;
	}

	private static function seq_question( array $pinned, int $seq ): ?int {
		foreach ( $pinned as $question_id => $answer ) {
			if ( (int) $answer['seq'] === $seq && $seq > 0 ) {
				return (int) $question_id;
			}
		}
		return null;
	}

	private static function nullable( ?string $value ): SqlPart {
		global $wpdb;
		return null === $value ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $value );
	}

	private static function nullable_int( $value ): SqlPart {
		return null === $value ? SqlPart::of( 'NULL' ) : SqlPart::of( '%d', (int) $value );
	}
}
