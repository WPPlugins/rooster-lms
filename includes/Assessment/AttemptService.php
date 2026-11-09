<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\UnitType;
use RoosterLMS\Core\Clock;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;
use RoosterLMS\Enrolment\AccessReason;
use RoosterLMS\Enrolment\EnrolmentStatus;
use RoosterLMS\I18n\Language;
use RoosterLMS\I18n\Switcher;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Progress\CompletedBy;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class AttemptService {

	public const TEXT_MAX = 500;

	public const ESSAY_MAX = 20000;

	public const FEEDBACK_MAX = 5000;

	public function start( int $user_id, int $item_id, string $lang, Actor $actor, int $device = Attempt::DEVICE_UNKNOWN, int $tz_offset = 0 ): AttemptStart {
		$device    = $device >= Attempt::DEVICE_PHONE && $device <= Attempt::DEVICE_DESKTOP ? $device : Attempt::DEVICE_UNKNOWN;
		$tz_offset = max( -Attempt::TZ_MAX, min( Attempt::TZ_MAX, $tz_offset ) );
		if ( ! $actor->is_learner() || $actor->user_id !== $user_id || $user_id <= 0 ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'reason' => AccessReason::ITEM_NOT_FOUND->value ) );
		}
		$unit = Services::unit_repo()->get_many( array( $item->unit_id ) )[ $item->unit_id ] ?? null;
		if ( null === $unit || UnitType::QUIZ !== $unit->type ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_a_quiz' ) );
		}
		if ( QuizMode::BANK->value === $unit->quiz_mode ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'bank' ) );
		}
		$decision = Services::gate()->can_complete_item( $user_id, $item_id );
		$closed = ! $decision->allowed && \RoosterLMS\Enrolment\AccessGate::read_only_reason( $decision->reason );
		if ( ! $closed && ( $decision->allowed || AccessReason::CONTENT_CONTROLLED !== $decision->reason ) ) {
			$reason = $decision->allowed ? AccessReason::NOT_ENROLLED : $decision->reason;
			DomainError::raise( $reason->error_code(), array( 'reason' => $reason->value ) );
		}
		$lang     = Language::normalize( '' !== $lang ? $lang : Switcher::current() );
		$settings = Services::quizzes()->settings( $item->unit_id );
		$policy = Services::policy_resolver()->for_learner( $user_id, $item_id );
		$why    = $closed ? $decision->reason : null;
		$work    = function () use ( $user_id, $item, $lang, $settings, $policy, $closed, $why, $device, $tz_offset ): array {
			global $wpdb;
			$now = Transaction::now();
			Services::people()->lock( $user_id );
			$rows = Db::rows(

					'SELECT e.status AS e_status, e.cycle AS e_cycle, a.* FROM %i e LEFT JOIN %i a ON a.user_id = e.user_id AND a.item_id = %d AND a.cycle = e.cycle WHERE e.user_id = %d AND e.course_id = %d ORDER BY a.attempt_no FOR UPDATE',
					Db::table( 'enrolments' ),
					Db::table( 'attempts' ),
					$item->id,
					$user_id,
					$item->course_id

			);
			if ( array() === $rows || EnrolmentStatus::ACTIVE->value !== (int) $rows[0]['e_status'] ) {
				DomainError::raise( ErrorCode::NOT_ENROLLED, array( 'reason' => AccessReason::NOT_ENROLLED->value ) );
			}
			$cycle    = (int) $rows[0]['e_cycle'];
			$attempts = array_values( array_filter( $rows, static fn( array $r ): bool => null !== $r['id'] ) );
			$counted  = 0;
			$passed   = false;
			$max_no   = 0;
			foreach ( $attempts as $row ) {
				$max_no = max( $max_no, (int) $row['attempt_no'] );
				if ( AttemptStatus::OPEN->value === (int) $row['status'] ) {
					$open = Attempt::from_row( $row );
					if ( $this->expired( $open, $now ) ) {
						return array( 'expired' => true );
					}
					return array(
						'attempt' => $open,
						'resumed' => true,
						'pinned'  => null,
					);
				}
				++$counted;
				$withheld = null !== $row['release_at'] && null === $row['released_at'];
				$passed   = $passed || ( QuizResult::PASSED->value === (int) $row['result'] && ! $withheld );
			}
			if ( $closed ) {
				DomainError::raise( $why->error_code(), array( 'reason' => $why->value ) );
			}
			$refused = $passed && ! $policy->retake_after_pass ? ErrorCode::ALREADY_PASSED : ( null !== $policy->max_attempts && $counted >= $policy->max_attempts ? ErrorCode::ATTEMPTS_EXHAUSTED : null );
			if ( null !== $refused && ! \RoosterLMS\Assessment\Reports\AttemptAllowances::read( $user_id, $item->id, $cycle, $counted, true ) ) {
				DomainError::raise( $refused );
			}
			$outside = $policy->in_window( $now );
			if ( null !== $outside ) {
				DomainError::raise(
					'window_closed' === $outside ? ErrorCode::WINDOW_CLOSED : ErrorCode::WINDOW_NOT_OPEN,
					array(
						'opens_at'  => $policy->opens_at,
						'closes_at' => $policy->closes_at,
					)
				);
			}
			$pinned     = Services::quiz_repo()->questions( $item->unit_id );
			$sequential = Delivery::SEQUENTIAL === $policy->delivery;
			$adaptive = $sequential && array() !== Services::banks()->adaptive( $item->unit_id );
			$pinned = array_merge( $pinned, Services::banks()->draw( $item->unit_id, array_map( static fn( array $q ): int => (int) $q['id'], $pinned ), ! $sequential ) );
			if ( array() === $pinned && ! $adaptive ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_questions' ) );
			}
			$token = bin2hex( random_bytes( 16 ) );
			$start = (int) strtotime( $now . ' UTC' );
			$rule       = $settings->rule();
			$disclosure = $policy->disclosure;
			$release_at = Disclosure::AFTER_WINDOW === $disclosure ? $policy->release_at : null;
			if ( Disclosure::AFTER_WINDOW === $disclosure && null === $release_at ) {
				$disclosure = Disclosure::AFTER_ATTEMPT;
			}
			$order  = array();
			$limits = array();
			if ( $sequential ) {
				$map = array();
				foreach ( $pinned as $q ) {
					$map[ (int) $q['id'] ] = (int) $q['version_id'];
				}
				foreach ( Services::quiz_repo()->view( $item->unit_id, $lang, $token, array_keys( $map ), $map )->questions as $i => $view ) {
					$order[ $view->id ] = $i + 1;
				}
				foreach ( $pinned as $q ) {
					$limits[ (int) $q['id'] ] = $policy->limit_ms( $q['time_limit'] ?? null, $q['type'] );
				}
			}
			$deadline = self::deadline_of( $start, $settings->time_limit_sec, $sequential && ! $adaptive ? $limits : array(), $policy->closes_at );
			$columns  = 'user_id, item_id, unit_id, course_id, cycle, attempt_no, token, lang, status, started_at, mode, org_id, cohort_id, delivery, disclosure, time_factor, current_seq, device, tz_offset';
			$holders  = '%d, %d, %d, %d, %d, %d, %s, %s, %d, %s, %d, %d, %d, %d, %d, %d, %d, %d, %d';
			$args     = array( Db::table( 'attempts' ), $user_id, $item->id, $item->unit_id, $item->course_id, $cycle, $max_no + 1, $token, $lang, AttemptStatus::OPEN->value, $now, $rule->mode->value, $policy->org_id, $policy->cohort_id, $policy->delivery->value, $disclosure->value, $policy->time_factor, $sequential ? 1 : 0, $device, $tz_offset );
			$optional = array(
				'pass_percent' => array( $rule->pass_percent, '%d' ),
				'deadline_at'  => array( $deadline, '%s' ),
				'release_at'   => array( $release_at, '%s' ),
			);
			foreach ( $optional as $column => $value ) {
				if ( null !== $value[0] ) {
					$columns .= ', ' . $column;
					$holders .= ', ' . $value[1];
					$args[]   = $value[0];
				}
			}
			Db::query( 'INSERT INTO %i (' . $columns . ') VALUES (' . $holders . ')', $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query is built above from constant SQL and placeholders only; every value is a replacement.
			$id = Db::insert_id();
			$attempt = Attempt::from_row(
				array(
					'id'           => $id,
					'user_id'      => $user_id,
					'item_id'      => $item->id,
					'unit_id'      => $item->unit_id,
					'course_id'    => $item->course_id,
					'cycle'        => $cycle,
					'attempt_no'   => $max_no + 1,
					'token'        => $token,
					'lang'         => $lang,
					'status'       => AttemptStatus::OPEN->value,
					'started_at'   => $now,
					'result'       => QuizResult::NONE->value,
					'deadline_at'  => $deadline,
					'mode'         => $rule->mode->value,
					'pass_percent' => $rule->pass_percent,
					'org_id'       => $policy->org_id,
					'cohort_id'    => $policy->cohort_id,
					'delivery'     => $policy->delivery->value,
					'disclosure'   => $disclosure->value,
					'time_factor'  => $policy->time_factor,
					'current_seq'  => $sequential ? 1 : 0,
					'release_at'   => $release_at,
					'device'       => $device,
					'tz_offset'    => $tz_offset,
				)
			);

			$values = array();
			$flags  = QuizMode::SURVEY === $rule->mode ? AttemptRepository::FLAG_SURVEY : 0;
			$now_ms = Clock::milliseconds();
			$first  = null;
			if ( array() === $pinned ) {
				$first = Services::sequential()->first_question( $attempt, $now_ms );
				if ( null === $first ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'no_questions' ) );
				}
				$f        = $first['answer'];
				$values[] = SqlPart::of( "(%d, %d, %d, '{}', 0, %d, %d, %d, %d, %s, ", $id, $first['question_id'], (int) $f['version_id'], (int) $f['position'], (int) $f['flags'], 1, (int) $f['limit_ms'], (string) $f['shown_at'] )->add( null === $f['deadline_at'] ? SqlPart::of( 'NULL)' ) : SqlPart::of( '%s)', (string) $f['deadline_at'] ) );
			}
			foreach ( array_values( $pinned ) as $i => $q ) {
				$qid   = (int) $q['id'];
				$seq   = $order[ $qid ] ?? 0;
				$limit = $limits[ $qid ] ?? 0;
				if ( 1 === $seq ) {
					$values[] = SqlPart::of( "(%d, %d, %d, '{}', 0, %d, %d, %d, %d, %s, ", $id, $qid, (int) $q['version_id'], $i + 1, $flags, $seq, $limit, Clock::ms_datetime( $now_ms ) )->add( $limit > 0 ? SqlPart::of( '%s)', Clock::ms_datetime( $now_ms + $limit ) ) : SqlPart::of( 'NULL)' ) );
				} else {
					$values[] = SqlPart::of( "(%d, %d, %d, '{}', 0, %d, %d, %d, %d, NULL, NULL)", $id, $qid, (int) $q['version_id'], $i + 1, $flags, $seq, $limit );
				}
			}
			Db::query( SqlPart::of( 'INSERT INTO %i (attempt_id, question_id, version_id, response, verdict, position, flags, seq, limit_ms, shown_at, deadline_at) VALUES ', Db::table( 'attempt_answers' ) )->add( SqlPart::join( ', ', $values ) ) );
			$map    = array();
			$served = null;
			foreach ( $pinned as $q ) {
				$map[ (int) $q['id'] ] = (int) $q['version_id'];
				if ( $sequential && 1 === ( $order[ (int) $q['id'] ] ?? 0 ) ) {
					$served = array( (int) $q['id'], array() );
				}
			}
			if ( null !== $first ) {
				$map[ $first['question_id'] ] = (int) $first['answer']['version_id'];
				$served                       = array( $first['question_id'], $first['context'] );
			}
			return array(
				'attempt' => $attempt,
				'resumed' => false,
				'pinned'  => $map,
				'served'  => $served,
			);
		};
		$started = Transaction::run( $work );
		if ( ! empty( $started['expired'] ) ) {
			$this->close_expired( $user_id, $item_id );
			$started = Transaction::run( $work );
			if ( ! empty( $started['expired'] ) ) {
				DomainError::raise( ErrorCode::ATTEMPT_CLOSED );
			}
		}
		$attempt = $started['attempt'];
		if ( ! $started['resumed'] ) {
			Transaction::after_commit(
				static function () use ( $attempt ): void {
					do_action( 'rooster_lms_attempt_started', $attempt->id, $attempt->user_id, $attempt->item_id, $attempt->course_id, $attempt->cycle, $attempt->delivery->slug() );
				}
			);
			if ( isset( $started['served'] ) ) {
				SequentialAttempts::served( $attempt->id, (int) $started['served'][0], 1, (array) $started['served'][1] );
			}
		}
		if ( Delivery::SEQUENTIAL === $attempt->delivery ) {
			$step = $started['resumed']
				? Services::sequential()->current( $attempt->id, $attempt->token, Actor::learner( $user_id ) )
				: Services::sequential()->step_for( $attempt, $lang );
			$full = Services::quiz_repo()->view( $attempt->unit_id, '' !== $attempt->lang ? $attempt->lang : $lang, $attempt->token, array(), array() );
			$view = new QuizView( $attempt->unit_id, array(), $full->max_points, $full->mode, $full->pass_percent );
			return new AttemptStart( $step->attempt, (bool) $started['resumed'], $view, $step->attempt->deadline_at, $step, $policy );
		}
		if ( null !== $started['pinned'] ) {
			$pinned = $started['pinned'];
		} else {
			$pinned = AttemptRepository::pinned_order( $attempt->unit_id, Services::attempt_repo()->answers( $attempt->id ) );
		}
		$view = Services::quiz_repo()->view( $attempt->unit_id, '' !== $attempt->lang ? $attempt->lang : $lang, $attempt->token, array_keys( $pinned ), $pinned );
		return new AttemptStart( $attempt, (bool) $started['resumed'], $view, $attempt->deadline_at, null, $policy );
	}

	public static function device( int $client, string $mobile_hint, string $user_agent ): int {
		if ( $client >= Attempt::DEVICE_PHONE && $client <= Attempt::DEVICE_DESKTOP ) {
			return $client;
		}
		if ( '?1' === trim( $mobile_hint ) ) {
			return Attempt::DEVICE_PHONE;
		}
		$ua = trim( $user_agent );
		if ( '' === $ua ) {
			return Attempt::DEVICE_UNKNOWN;
		}
		if ( 1 === preg_match( '/iPad|Tablet|PlayBook|Kindle|Silk/i', $ua ) || ( 1 === preg_match( '/Android/i', $ua ) && 1 !== preg_match( '/Mobile/i', $ua ) ) ) {
			return Attempt::DEVICE_TABLET;
		}
		if ( 1 === preg_match( '/Mobi|iPhone|iPod|Windows Phone/i', $ua ) ) {
			return Attempt::DEVICE_PHONE;
		}
		return Attempt::DEVICE_DESKTOP;
	}

	private static function deadline_of( int $start, ?int $time_limit, array $limits, ?string $closes_at ): ?string {
		$ends = array();
		if ( null !== $time_limit ) {
			$ends[] = $start + $time_limit;
		}
		if ( array() !== $limits && ! in_array( 0, $limits, true ) ) {
			$grace  = SequentialAttempts::grace_ms();
			$ends[] = $start + (int) ceil( ( array_sum( $limits ) + count( $limits ) * $grace ) / 1000 ) + 60;
		}
		if ( null !== $closes_at ) {
			$ends[] = (int) strtotime( $closes_at . ' UTC' );
		}
		return array() === $ends ? null : gmdate( 'Y-m-d H:i:s', min( $ends ) );
	}

	public function submit( int $attempt_id, string $token, array $answers, Actor $actor ): AttemptOutcome {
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
		$settings    = Services::quizzes()->settings( $attempt->unit_id );
		$require_all = $settings->require_all;
		$result      = Transaction::run(
			function () use ( $attempt, $answers, $actor, $require_all ): array {
			$now = Transaction::now();
				Services::people()->lock( $attempt->user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt->id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$locked = Attempt::from_row( $row );
				if ( AttemptStatus::OPEN !== $locked->status ) {
					if ( AttemptStatus::ABANDONED === $locked->status ) {
						DomainError::raise( ErrorCode::ATTEMPT_CLOSED, array( 'status' => $locked->status->slug() ) );
					}
					return array(
						'attempt'  => $locked,
						'replayed' => true,
						'item'     => false,
						'course'   => false,
					);
				}
				$pinned = $this->pinned_locked( $locked->id );
				if ( Delivery::SEQUENTIAL === $locked->delivery ) {
					if ( array() !== $answers ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'sequential' ) );
					}
					if ( ! $this->expired( $locked, $now ) && ! Requirement::at_deadline( $locked, $now ) ) {
						$given = array();
						foreach ( $pinned as $question_id => $answer ) {
							$given[ $question_id ] = 0 !== ( $answer['flags'] & AttemptRepository::FLAG_TIMED_OUT ) ? array( 'timed_out' => true ) : $answer['response'];
						}
						Requirement::enforce( $locked, $pinned, $given, $require_all );
					}
					$done = $this->close_locked( $row, $pinned, false, $actor, $now );
					return array_merge( $done, array( 'replayed' => false ) );
				}
				$responses = Services::response_validator()->responses( $answers, $pinned );
				$late      = $this->expired( $locked, $now );
				if ( ! $late && ! Requirement::at_deadline( $locked, $now ) ) {
					Requirement::enforce( $locked, $pinned, $responses, $require_all );
				}
				$done = $this->finalise_locked( $row, $pinned, $responses, $late, $actor, $now );
				return array_merge( $done, array( 'replayed' => false ) );
			}
		);
		return $this->outcome( $result, $settings );
	}

	public function grade( int $attempt_id, array $grades, Actor $grader ): AttemptOutcome {
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		if ( ! $grader->is_trusted() && ( $grader->is_learner() || ! Services::grade_access()->can_grade( $grader->user_id, $attempt ) ) ) {
			DomainError::raise( ErrorCode::FORBIDDEN );
		}
		$clean = array();
		foreach ( $grades as $question_id => $grade ) {
			$grade    = is_array( $grade ) ? $grade : array();
			$points   = $grade['points'] ?? null;
			$feedback = isset( $grade['feedback'] ) && is_string( $grade['feedback'] ) ? $grade['feedback'] : '';
			if ( ! is_numeric( $points ) || (int) $question_id <= 0 ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'points' ) );
			}
			if ( ! mb_check_encoding( $feedback, 'UTF-8' ) || mb_strlen( $feedback ) > self::FEEDBACK_MAX ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'feedback' ) );
			}
			$clean[ (int) $question_id ] = array(
				'points'   => round( (float) $points, 2 ),
				'feedback' => $feedback,
			);
		}
		if ( array() === $clean ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'points' ) );
		}
		$settings = Services::quizzes()->settings( $attempt->unit_id );
		$result   = Transaction::run(
			function () use ( $attempt, $clean, $grader ): array {
			$now = Transaction::now();
				Services::people()->lock( $attempt->user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt->id );
				if ( null === $row ) {
					DomainError::raise( ErrorCode::NOT_FOUND );
				}
				$locked = Attempt::from_row( $row );
				if ( QuizMode::SURVEY === $locked->mode ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_manual' ) );
				}
				if ( AttemptStatus::ABANDONED === $locked->status ) {
					DomainError::raise( ErrorCode::ATTEMPT_CLOSED, array( 'status' => $locked->status->slug() ) );
				}
				if ( AttemptStatus::NEEDS_REVIEW !== $locked->status && AttemptStatus::GRADED !== $locked->status ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_submitted' ) );
				}
				$pinned  = $this->pinned_locked( $locked->id );
				$changed = false;
				foreach ( $clean as $question_id => $grade ) {
					$answer = $pinned[ $question_id ] ?? null;
					if ( null === $answer || QuestionType::ESSAY !== $answer['key']->type || 0 !== $answer['flags'] ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_manual' ) );
					}
					if ( $grade['points'] < 0.0 || $grade['points'] > $answer['max'] + 0.001 ) {
						DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'points' ) );
					}
					$same = null !== $answer['points'] && abs( (float) $answer['points'] - $grade['points'] ) < 0.005 && (string) $answer['feedback'] === $grade['feedback'];
					if ( $same ) {
						continue;
					}
					$verdict = AnswerVerdict::of_points( $grade['points'], $answer['max'] );
					Db::query( 'UPDATE %i SET points = %f, verdict = %d, graded_by = %d, graded_at = %s, feedback = %s WHERE attempt_id = %d AND question_id = %d', Db::table( 'attempt_answers' ), $grade['points'], $verdict->value, $grader->user_id, $now, $grade['feedback'], $locked->id, $question_id );
					$pinned[ $question_id ]['points']    = $grade['points'];
					$pinned[ $question_id ]['verdict']   = $verdict;
					$pinned[ $question_id ]['feedback']  = $grade['feedback'];
					$pinned[ $question_id ]['graded_by'] = $grader->user_id;
					$pinned[ $question_id ]['graded_at'] = $now;
					$changed                             = true;
				}
				if ( ! $changed ) {
					return array(
						'attempt'  => $locked,
						'replayed' => true,
						'item'     => false,
						'course'   => false,
					);
				}
				$pending = false;
				foreach ( $pinned as $answer ) {
					$pending = $pending || AnswerVerdict::PENDING === $answer['verdict'];
				}
				if ( $pending ) {
					Services::attempt_repo()->prime( $locked, self::answers_of( $pinned ) );
					return array(
						'attempt'  => $locked,
						'replayed' => false,
						'item'     => false,
						'course'   => false,
					);
				}
				$totals = self::totals( $pinned );
				$outcome = self::outcome_of( $locked, $pinned, $totals, AttemptRule::of( $locked )->result_of( $totals['score_pct'] ), AttemptStatus::GRADED );
				$score   = $outcome['score_pct'];
				$res     = $outcome['result'];
				Db::query( 'UPDATE %i SET status = %d, result = %d, points = %f, max_points = %f, score_pct = %f, graded_at = %s WHERE id = %d', Db::table( 'attempts' ), AttemptStatus::GRADED->value, $res->value, $totals['points'], $totals['max'], $score, $now, $locked->id );
				$events = array( new Event( Verb::ATTEMPT_GRADED, $grader, $locked->user_id, $locked->course_id, $locked->item_id, 0, $locked->cycle, $score, $locked->id ) );
				if ( $res !== $locked->result && QuizResult::NONE !== $res ) {
					$events[] = new Event( QuizResult::PASSED === $res ? Verb::PASSED : Verb::FAILED, $grader, $locked->user_id, $locked->course_id, $locked->item_id, 0, $locked->cycle, $score, $locked->id );
				}
				$fresh = Attempt::from_row(
					array_merge(
						$row,
						array(
							'status'     => AttemptStatus::GRADED->value,
							'result'     => $res->value,
							'points'     => $totals['points'],
							'max_points' => $totals['max'],
							'score_pct'  => $score,
							'graded_at'  => $now,
						)
					)
				);
				Services::attempt_repo()->prime( $fresh, self::answers_of( $pinned ) );
				$effect = $this->item_effect( $fresh, Actor::system(), false, 0, $events );
				if ( ! $fresh->withheld() ) {
					$this->after_graded( $fresh, $grader->user_id );
				}
				return array(
					'attempt'  => $fresh,
					'replayed' => false,
					'item'     => $effect['item'],
					'course'   => $effect['course'],
				);
			}
		);
		return $this->outcome( $result, $settings );
	}

	public function item_effect( Attempt $a, Actor $actor, bool $new_attempt, int $seconds, array $events = array(), ?QuizMode $mode = null ): array {
		global $wpdb;
		$visible  = Attempt::visible_sql();
		$withheld = SqlPart::of( '(release_at IS NOT NULL AND released_at IS NULL AND status IN (%d, %d))', AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value );
		$facts    = Db::row( SqlPart::of( 'SELECT MAX(CASE WHEN status = %d AND ' . $visible . ' THEN score_pct END) AS best, MAX(result = %d AND ' . $visible . ') AS passed, MAX(status IN (%d, %d)) AS submitted, MAX(', AttemptStatus::GRADED->value, QuizResult::PASSED->value, AttemptStatus::GRADED->value, AttemptStatus::NEEDS_REVIEW->value )->add( $withheld )->add( ') AS awaiting, MAX(' )->add( $withheld )->add( ' AND result = %d) AS awaiting_pass FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d FOR UPDATE', QuizResult::PASSED->value, Db::table( 'attempts' ), $a->user_id, $a->item_id, $a->cycle ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $visible is Attempt::visible_sql() (constant SQL) and $withheld is built by $wpdb->prepare() above.
		$best     = $facts['best'] ?? null;
		$item     = Services::curriculum_repo()->items( array( $a->item_id ) )[ $a->item_id ] ?? null;
		$rule     = null === $item ? QuizCompletion::PASS : $item->rules->quiz_completion;
		if ( ( $mode ?? $a->mode )->completes_on_submit() ) {
			$rule = QuizCompletion::ATTEMPT;
		}
		$met = 1 === (int) ( QuizCompletion::PASS === $rule ? ( $facts['passed'] ?? 0 ) : ( $facts['submitted'] ?? 0 ) );
		$set   = 0;
		$clear = 0;
		if ( null !== $a->release_at ) {
			$both = \RoosterLMS\Progress\ProgressRepository::AWAITING_RESULTS | \RoosterLMS\Progress\ProgressRepository::MAY_CONTINUE;
			if ( 1 === (int) ( $facts['awaiting'] ?? 0 ) && QuizCompletion::PASS === $rule && ! $met ) {
				$set     = \RoosterLMS\Progress\ProgressRepository::AWAITING_RESULTS;
				$sealing = Services::policy_resolver()->for_scope( $a->item_id, $a->org_id, $a->cohort_id )->sealed_progress;
				if ( $sealing->may_continue( 1 === (int) ( $facts['awaiting_pass'] ?? 0 ) ? QuizResult::PASSED : QuizResult::FAILED ) ) {
					$set |= \RoosterLMS\Progress\ProgressRepository::MAY_CONTINUE;
				}
			} else {
				$clear = $both;
			}
			Services::learner_view()->remember( $a->id, $met || 0 !== ( $set & \RoosterLMS\Progress\ProgressRepository::MAY_CONTINUE ) );
		}
		$effect = Services::progress()->quiz_result_locked( $a->user_id, $a->item_id, $a->cycle, null === $best ? null : (float) $best, $seconds, $actor, $new_attempt, $met, $events, $set, $clear, $a->started_at );
		return array(
			'item'   => $effect['item'],
			'course' => $effect['course'],
		);
	}

	public function attempts_left( int $user_id, int $item_id, int $cycle ): int {
		$item = Services::curriculum_repo()->items( array( $item_id ) )[ $item_id ] ?? null;
		if ( null === $item ) {
			return 0;
		}
		$resolved = Services::policy_resolver()->resolved( $user_id, $item_id );
		if ( null === $resolved && PolicyRepository::any() ) {
			$resolved = Services::policy_resolver()->for_learner( $user_id, $item_id );
		}
		$max = null === $resolved ? Services::quizzes()->settings( $item->unit_id )->max_attempts : $resolved->max_attempts;
		if ( null === $max ) {
			return -1;
		}
		$used = count( array_filter( Services::attempt_repo()->for_learner( $user_id, $item_id, $cycle ), static fn( Attempt $a ): bool => $a->status->counts() ) );
		$left = max( 0, $max - $used );
		return 0 === $left && \RoosterLMS\Assessment\Reports\AttemptAllowances::read( $user_id, $item_id, $cycle, $used ) ? 1 : $left;
	}

	public static function grace( int $unit_id ): int {
		return max( 0, (int) apply_filters( 'rooster_lms_quiz_grace_seconds', 120, $unit_id ) );
	}

	private function close_expired( int $user_id, int $item_id ): void {
		$open = Db::col( 'SELECT id FROM %i WHERE user_id = %d AND item_id = %d AND status = %d AND deadline_at IS NOT NULL ORDER BY id /* outside-tx */', Db::table( 'attempts' ), $user_id, $item_id, AttemptStatus::OPEN->value );
		foreach ( $open as $id ) {
			$this->close_expired_one( (int) $id );
		}
	}

	public function close_expired_one( int $attempt_id ): bool {
		$attempt = Services::attempt_repo()->get( $attempt_id );
		if ( null === $attempt || AttemptStatus::OPEN !== $attempt->status || ! $this->expired( $attempt, Clock::now() ) ) {
			return false;
		}
		return (bool) Transaction::run(
			function () use ( $attempt ): bool {
			Services::people()->lock( $attempt->user_id );
				$row = Db::row( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Db::table( 'attempts' ), $attempt->id );
				if ( null === $row || AttemptStatus::OPEN->value !== (int) $row['status'] ) {
					return false;
				}
				$pinned = $this->pinned_locked( (int) $row['id'] );
				if ( Delivery::SEQUENTIAL === ( Delivery::tryFrom( (int) $row['delivery'] ) ?? Delivery::ALL ) ) {
					$this->close_locked( $row, $pinned, true, Actor::system(), Transaction::now() );
					return true;
				}
				$stored = array();
				foreach ( $pinned as $question_id => $answer ) {
					$stored[ $question_id ] = $answer['response'];
				}
				$this->finalise_locked( $row, $pinned, $stored, true, Actor::system(), Transaction::now() );
				return true;
			}
		);
	}

	public function close_locked( array $row, array $pinned, bool $timeout, Actor $actor, string $now ): array {
		$now_ms = Clock::milliseconds();
		$grace  = SequentialAttempts::grace_ms();
		$facts  = array();
		$locked = Attempt::from_row( $row );
		foreach ( $pinned as $question_id => $answer ) {
			if ( null !== $answer['answered_at'] || 0 !== ( $answer['flags'] & AttemptRepository::FLAG_TIMED_OUT ) ) {
				continue;
			}
			$deadline = Clock::datetime_ms( $answer['deadline_at'] );
			$expired  = null !== $deadline && $now_ms > $deadline + $grace;
			if ( $timeout || $expired ) {
				$pinned[ $question_id ]['flags']      |= AttemptRepository::FLAG_TIMED_OUT;
				$pinned[ $question_id ]['response']    = array();
				$pinned[ $question_id ]['response_ms'] = $answer['limit_ms'];
				if ( null !== $answer['shown_at'] ) {
					$facts[] = SequentialAttempts::timeout_fact( $locked, (int) $question_id, $pinned[ $question_id ], $now_ms );
				}
			}
		}
		SequentialAttempts::record_facts( $locked, $facts );
		$stored = array();
		foreach ( $pinned as $question_id => $answer ) {
			$stored[ $question_id ] = $answer['response'];
		}
		return $this->finalise_locked( $row, $pinned, $stored, false, $actor, $now );
	}

	public function finalise_locked( array $row, array $pinned, array $responses, bool $late, Actor $actor, string $now ): array {
		global $wpdb;
		$locked = Attempt::from_row( $row );
		$late   = $late && Delivery::SEQUENTIAL !== $locked->delivery;
		$rule   = AttemptRule::of( $locked );
		$survey = ! $rule->mode->scores();
		$grader = Services::grader();
		$values = array();
		$timing = Delivery::SEQUENTIAL === $locked->delivery;
		foreach ( $pinned as $question_id => $answer ) {
			$response                           = $responses[ $question_id ] ?? array();
			$graded                             = $survey ? new GradeResult( AnswerVerdict::RECORDED, null, $answer['max'] ) : $grader->grade( $answer['key'], $answer['max'], $response );
			$pinned[ $question_id ]['points']   = $graded->points;
			$pinned[ $question_id ]['verdict']  = $graded->verdict;
			$pinned[ $question_id ]['response'] = $response;
			$json                               = (string) wp_json_encode( (object) $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$value                              = null === $graded->points
				? SqlPart::of( '(%d, %d, %d, %s, %d, NULL', $locked->id, $question_id, $answer['version_id'], $json, $graded->verdict->value )
				: SqlPart::of( '(%d, %d, %d, %s, %d, %f', $locked->id, $question_id, $answer['version_id'], $json, $graded->verdict->value, $graded->points );
			if ( $timing ) {
				$value = $value->add( SqlPart::of( ', %d, ', (int) ( $answer['flags'] ?? 0 ) )->add( self::sql_nullable( $answer['shown_at'] ?? null ) )->add( ', ' )->add( self::sql_nullable( $answer['deadline_at'] ?? null ) )->add( ', ' )->add( self::sql_nullable( $answer['answered_at'] ?? null ) )->add( ', ' )->add( null === ( $answer['response_ms'] ?? null ) ? SqlPart::of( 'NULL' ) : SqlPart::of( '%d', (int) $answer['response_ms'] ) )->add( ', ' )->add( SequentialAttempts::measure_values( $answer ) ) );
			}
			$values[] = $value->add( ')' );
		}
		if ( array() !== $values ) {
			$columns = 'attempt_id, question_id, version_id, response, verdict, points' . ( $timing ? ', flags, shown_at, deadline_at, answered_at, response_ms, ' . SequentialAttempts::MEASURE_COLUMNS : '' );
			Db::query(
				SqlPart::of( 'INSERT INTO %i', Db::table( 'attempt_answers' ) )->add( ' (' . $columns . ') VALUES ' )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE response = VALUES(response), verdict = VALUES(verdict), points = VALUES(points)' . ( $timing ? ', flags = VALUES(flags), shown_at = VALUES(shown_at), deadline_at = VALUES(deadline_at), answered_at = VALUES(answered_at), response_ms = VALUES(response_ms), ' . SequentialAttempts::MEASURE_UPDATE : '' ) )
			);
		}
		\RoosterLMS\H5P\Engine::record_verification( $pinned );
		$totals  = self::totals( $pinned );
		$pending = false;
		foreach ( $pinned as $answer ) {
			$pending = $pending || AnswerVerdict::PENDING === $answer['verdict'];
		}
		if ( $late ) {
			$status = AttemptStatus::ABANDONED;
			$result = $rule->mode->decides_result() ? QuizResult::FAILED : QuizResult::NONE;
		} elseif ( $pending ) {
			$status = AttemptStatus::NEEDS_REVIEW;
			$result = QuizResult::NONE;
		} else {
			$status = AttemptStatus::GRADED;
			$result = $rule->result_of( $totals['score_pct'] );
		}
		if ( ! $survey ) {
			$outcome             = self::outcome_of( $locked, $pinned, $totals, $result, $status );
			$totals['score_pct'] = $outcome['score_pct'];
			$result              = $outcome['result'];
		}
		$duration = max( 0, (int) strtotime( $now . ' UTC' ) - (int) strtotime( $locked->started_at . ' UTC' ) );
		if ( $survey ) {
			$totals = array(
				'points'    => null,
				'max'       => null,
				'score_pct' => null,
			);
			Db::query( 'UPDATE %i SET status = %d, result = %d, submitted_at = %s, points = NULL, max_points = NULL, score_pct = NULL, duration_sec = %d WHERE id = %d', Db::table( 'attempts' ), $status->value, $result->value, $now, $duration, $locked->id );
		} else {
			Db::query( 'UPDATE %i SET status = %d, result = %d, submitted_at = %s, points = %f, max_points = %f, score_pct = %f, duration_sec = %d WHERE id = %d', Db::table( 'attempts' ), $status->value, $result->value, $now, $totals['points'], $totals['max'], $totals['score_pct'], $duration, $locked->id );
		}
		$final  = AttemptStatus::NEEDS_REVIEW !== $status;
		$events = array( new Event( Verb::ATTEMPT_SUBMITTED, $actor, $locked->user_id, $locked->course_id, $locked->item_id, 0, $locked->cycle, $final ? $totals['score_pct'] : null, $locked->id ) );
		if ( $final && QuizResult::NONE !== $result ) {
			$events[] = new Event( QuizResult::PASSED === $result ? Verb::PASSED : Verb::FAILED, $actor, $locked->user_id, $locked->course_id, $locked->item_id, 0, $locked->cycle, $totals['score_pct'], $locked->id );
		}
		$fresh = Attempt::from_row(
			array_merge(
				$row,
				array(
					'status'       => $status->value,
					'result'       => $result->value,
					'submitted_at' => $now,
					'points'       => $totals['points'],
					'max_points'   => $totals['max'],
					'score_pct'    => $totals['score_pct'],
					'duration_sec' => $duration,
				)
			)
		);
		Services::attempt_repo()->prime( $fresh, self::answers_of( $pinned ) );
		$effect = $this->item_effect( $fresh, $actor->is_learner() ? $actor : Actor::system(), true, min( $duration, DAY_IN_SECONDS ), $events );
		$withheld = $fresh->withheld();
		Transaction::after_commit(
			static function () use ( $fresh, $withheld ): void {
				do_action( 'rooster_lms_attempt_submitted', $fresh->id, $fresh->user_id, $fresh->item_id, $fresh->course_id, $fresh->cycle, $withheld ? 'withheld' : $fresh->status->slug() );
				if ( $withheld ) {
					do_action( 'rooster_lms_attempt_withheld', $fresh->id, $fresh->user_id, $fresh->item_id, $fresh->result->slug(), (float) $fresh->score_pct, (string) $fresh->release_at );
				}
			}
		);
		if ( $final && ! $withheld ) {
			$this->after_graded( $fresh, 0 );
		}
		return array(
			'attempt' => $fresh,
			'item'    => $effect['item'],
			'course'  => $effect['course'],
		);
	}

	private static function sql_nullable( ?string $value ): SqlPart {
		global $wpdb;
		return null === $value ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $value );
	}

	public const OUTCOME_NOTE_MAX = 500;

	private static array $notes = array();

	public static function outcome_of( Attempt $attempt, array $pinned, array $totals, QuizResult $result, AttemptStatus $status ): array {
		$out = array(
			'points'     => (float) $totals['points'],
			'max_points' => (float) $totals['max'],
			'score_pct'  => (float) $totals['score_pct'],
			'result'     => $result,
			'note'       => '',
		);
		unset( self::$notes[ $attempt->id ] );
		if ( ! has_filter( 'rooster_lms_attempt_outcome' ) ) {
			return $out;
		}
		$filtered = apply_filters( 'rooster_lms_attempt_outcome', array_merge( $out, array( 'result' => $result->slug() ) ), $attempt, self::answers_of( $pinned ) );
		if ( ! is_array( $filtered ) ) {
			return $out;
		}
		$pct = $filtered['score_pct'] ?? null;
		if ( ( is_int( $pct ) || is_float( $pct ) || ( is_string( $pct ) && is_numeric( $pct ) ) ) && is_finite( (float) $pct ) && (float) $pct >= 0.0 && (float) $pct <= 100.0 ) {
			$out['score_pct'] = round( (float) $pct, 2 );
		}
		$given = $filtered['result'] ?? null;
		if ( is_string( $given ) ) {
			$given = QuizResult::tryFrom( array( 'none' => 0, 'passed' => 1, 'failed' => 2 )[ strtolower( $given ) ] ?? -1 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- the slugs.
		}
		if ( $given instanceof QuizResult && QuizResult::NONE !== $given && AttemptStatus::GRADED === $status && $attempt->mode->decides_result() ) {
			$out['result'] = $given;
		}
		$note = $filtered['note'] ?? '';
		if ( is_string( $note ) && '' !== trim( $note ) ) {
			$out['note']                 = mb_substr( trim( wp_strip_all_tags( $note ) ), 0, self::OUTCOME_NOTE_MAX );
			self::$notes[ $attempt->id ] = $out['note'];
		}
		return $out;
	}

	public static function outcome_note( int $attempt_id ): string {
		return self::$notes[ $attempt_id ] ?? '';
	}

	public static function answers_of( array $pinned ): array {
		$out = array();
		foreach ( $pinned as $question_id => $answer ) {
			$out[ (int) $question_id ] = array(
				'version_id'       => (int) $answer['version_id'],
				'shown_version_id' => (int) ( $answer['shown_version_id'] ?? $answer['version_id'] ),
				'response'         => (array) $answer['response'],
				'verdict'          => $answer['verdict'],
				'points'           => null === $answer['points'] ? null : (float) $answer['points'],
				'graded_by'        => (int) ( $answer['graded_by'] ?? 0 ),
				'graded_at'        => $answer['graded_at'] ?? null,
				'feedback'         => $answer['feedback'],
				'position'         => (int) ( $answer['position'] ?? 0 ),
				'flags'            => (int) ( $answer['flags'] ?? 0 ),
				'seq'              => (int) ( $answer['seq'] ?? 0 ),
				'limit_ms'         => (int) ( $answer['limit_ms'] ?? 0 ),
				'shown_at'         => $answer['shown_at'] ?? null,
				'deadline_at'      => $answer['deadline_at'] ?? null,
				'answered_at'      => $answer['answered_at'] ?? null,
				'response_ms'      => isset( $answer['response_ms'] ) ? (int) $answer['response_ms'] : null,
				'hidden_ms'        => isset( $answer['hidden_ms'] ) ? (int) $answer['hidden_ms'] : null,
				'first_input_ms'   => isset( $answer['first_input_ms'] ) ? (int) $answer['first_input_ms'] : null,
				'last_change_ms'   => isset( $answer['last_change_ms'] ) ? (int) $answer['last_change_ms'] : null,
				'changes'          => (int) ( $answer['changes'] ?? 0 ),
				'confidence'       => (int) ( $answer['confidence'] ?? 0 ),
			);
		}
		return $out;
	}

	private function after_graded( Attempt $a, int $grader_id ): void {
		Transaction::after_commit(
			static function () use ( $a, $grader_id ): void {
				do_action( 'rooster_lms_attempt_graded', $a->id, $a->user_id, $a->item_id, $a->result->slug(), (float) $a->score_pct, $grader_id );
			}
		);
	}

	public function pinned_locked( int $attempt_id ): array {
		$rows = Db::rows(

				'SELECT aa.question_id, aa.version_id, aa.shown_version_id, aa.response, aa.verdict, aa.points, aa.graded_by, aa.graded_at, aa.feedback, aa.position, aa.flags, aa.seq, aa.limit_ms, aa.shown_at, aa.deadline_at, aa.answered_at, aa.response_ms, aa.hidden_ms, aa.first_input_ms, aa.last_change_ms, aa.changes, aa.confidence, q.uuid, q.is_required, q.unit_id, q.global_uuid, q.origin_uuid, q.calib_epoch, q.eff_skill_id FROM %i aa JOIN %i q ON q.id = aa.question_id WHERE aa.attempt_id = %d ORDER BY aa.question_id FOR UPDATE',
				Db::table( 'attempt_answers' ),
				Db::table( 'questions' ),
				$attempt_id

		);
		return $this->pinned_rows( $rows );
	}

	public function pinned_rows( array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}
		$versions = Services::quiz_repo()->versions( array_map( static fn( array $r ): int => (int) $r['version_id'], $rows ) );
		$out      = array();
		foreach ( $rows as $row ) {
			$answer  = AttemptRepository::answer( $row );
			$version = $versions[ $answer['version_id'] ] ?? null;
			if ( null === $version ) {
				continue;
			}
			$out[ (int) $row['question_id'] ] = array(
				'version_id'       => $answer['version_id'],
				'shown_version_id' => $answer['shown_version_id'],
				'key'              => $version['key'],
				'max'              => self::weighted_max( $version['key'], (float) $version['points'], (int) ( $row['unit_id'] ?? 0 ) ),
				'uuid'             => (string) $row['uuid'],
				'response'         => $answer['response'],
				'verdict'          => $answer['verdict'],
				'points'           => $answer['points'],
				'graded_by'        => $answer['graded_by'],
				'graded_at'        => $answer['graded_at'],
				'feedback'         => $answer['feedback'],
				'position'         => $answer['position'],
				'flags'            => $answer['flags'],
				'imported'         => 0 !== ( $answer['flags'] & 1 ) || ! empty( $answer['response']['imported'] ),
				'seq'              => $answer['seq'],
				'limit_ms'         => $answer['limit_ms'],
				'shown_at'         => $answer['shown_at'],
				'deadline_at'      => $answer['deadline_at'],
				'answered_at'      => $answer['answered_at'],
				'response_ms'      => $answer['response_ms'],
				'required'         => ! empty( $row['is_required'] ),
				'hidden_ms'        => $answer['hidden_ms'],
				'first_input_ms'   => $answer['first_input_ms'],
				'last_change_ms'   => $answer['last_change_ms'],
				'changes'          => $answer['changes'],
				'confidence'       => $answer['confidence'],
				'global_uuid'      => (string) ( $row['global_uuid'] ?? '' ),
				'origin_uuid'      => isset( $row['origin_uuid'] ) ? (string) $row['origin_uuid'] : null,
				'calib_epoch'      => (int) ( $row['calib_epoch'] ?? 1 ),
				'eff_skill_id'     => (int) ( $row['eff_skill_id'] ?? 0 ),
				'question_unit'    => (int) ( $row['question_unit_id'] ?? $row['unit_id'] ?? 0 ),
			);
		}
		return $out;
	}

	public static function totals( array $answers ): array {
		$points = 0.0;
		$max    = 0.0;
		foreach ( $answers as $answer ) {
			$points += (float) ( $answer['points'] ?? 0.0 );
			$max    += (float) $answer['max'];
		}
		$points = round( $points, 2 );
		$max    = round( $max, 2 );
		return array(
			'points'    => $points,
			'max'       => $max,
			'score_pct' => $max > 0.0 ? round( min( 100.0, $points * 100.0 / $max ), 2 ) : 100.0,
		);
	}

	public static function weighted_max( QuestionKey $key, float $points, int $unit_id ): float {
		if ( QuestionType::H5P !== $key->type || $unit_id <= 0 ) {
			return $points;
		}
		return Services::quizzes()->settings( $unit_id )->h5p_counts ? $points : 0.0;
	}

	private function expired( Attempt $a, string $now ): bool {
		if ( null === $a->deadline_at ) {
			return false;
		}
		return (int) strtotime( $now . ' UTC' ) > (int) strtotime( $a->deadline_at . ' UTC' ) + self::grace( $a->unit_id );
	}

	private function outcome( array $result, QuizSettings $settings ): AttemptOutcome {
		unset( $settings );
		$attempt = $result['attempt'];
		$left = $this->attempts_left( $attempt->user_id, $attempt->item_id, $attempt->cycle );
		return new AttemptOutcome( $attempt, (bool) $result['replayed'], (bool) $result['item'], (bool) $result['course'], $left );
	}
}
