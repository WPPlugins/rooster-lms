<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\AttemptRule;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\MasterStudy\Steps\QuizzesStep as MasterStudyQuizzes;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class AttemptsStep extends TutorStep {

	private const FLAG_IMPORTED = 1;
	private const FLAG_TIMEOUT  = 8;

	public function key(): string {
		return 'attempts';
	}

	protected function source_type(): string {
		return 'attempt';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ATTEMPT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		unset( $c );
		if ( ! RawReader::has_table( Schema::T_ATTEMPTS ) ) {
			return array();
		}
		$rows = RawReader::rows( Schema::T_ATTEMPTS, 'attempt_id', self::after_id( $after ), $limit );
		if ( array() === $rows ) {
			return array();
		}
		$ids     = array_map( static fn( array $r ): int => (int) $r['attempt_id'], $rows );
		$answers = array();
		if ( RawReader::has_table( Schema::T_ATT_ANSWER ) ) {
			foreach ( RawReader::rows_in( Schema::T_ATT_ANSWER, 'quiz_attempt_id', $ids, 'attempt_answer_id' ) as $a ) {
				$answers[ (int) $a['quiz_attempt_id'] ][] = array(
					'question' => (int) $a['question_id'],
					'given'    => (string) ( $a['given_answer'] ?? '' ),
					'mark'     => (float) ( $a['achieved_mark'] ?? 0 ),
					'minus'    => (float) ( $a['minus_mark'] ?? 0 ),
					'correct'  => null === ( $a['is_correct'] ?? null ) ? null : (int) $a['is_correct'],
				);
			}
		}
		$users   = RawReader::ids( array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$quizzes = RawReader::ids( array_map( static fn( array $r ): int => (int) $r['quiz_id'], $rows ) );
		$order   = array();
		if ( array() !== $users && array() !== $quizzes ) {
			$all = Db::rows( 'SELECT attempt_id, user_id, quiz_id FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $users ), '%d' ) ) . ') AND quiz_id IN (' . implode( ',', array_fill( 0, count( $quizzes ), '%d' ) ) . ') ORDER BY user_id, quiz_id, attempt_started_at, attempt_id', array_merge( array( $wpdb->prefix . Schema::T_ATTEMPTS ), $users, $quizzes ) );
			$n   = array();
			foreach ( $all as $r ) {
				$k                               = (int) $r['user_id'] . ':' . (int) $r['quiz_id'];
				$n[ $k ]                         = ( $n[ $k ] ?? 0 ) + 1;
				$order[ (int) $r['attempt_id'] ] = $n[ $k ];
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			$id         = (int) $r['attempt_id'];
			$out[ $id ] = array(
				'user'    => (int) $r['user_id'],
				'quiz'    => (int) $r['quiz_id'],
				'course'  => (int) ( $r['course_id'] ?? 0 ),
				'status'  => sanitize_key( (string) ( $r['attempt_status'] ?? '' ) ),
				'result'  => sanitize_key( (string) ( $r['result'] ?? '' ) ),
				'total'   => (float) ( $r['total_marks'] ?? 0 ),
				'earned'  => (float) ( $r['earned_marks'] ?? 0 ),
				'started' => TimeRules::from_local( (string) ( $r['attempt_started_at'] ?? '' ) ),
				'ended'   => TimeRules::from_local( (string) ( $r['attempt_ended_at'] ?? '' ) ),
				'no'      => $order[ $id ] ?? 1,
				'answers' => $answers[ $id ] ?? array(),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$user   = (int) $data['user'];
		$unit   = (int) ( Reader::objects( ObjectType::UNIT, array( (int) $data['quiz'] ) )[ (int) $data['quiz'] ] ?? 0 );
		$course = (int) ( Reader::objects( ObjectType::COURSE, array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0 );
		$quiz   = $unit > 0 ? ( Services::unit_repo()->get_many( array( $unit ) )[ $unit ] ?? null ) : null;
		$item   = $course > 0 && $unit > 0 ? (int) ( Reader::items( array( $course ) )[ $course . ':' . $unit ] ?? 0 ) : 0;
		if ( $item <= 0 && null !== $quiz ) {
			$first  = Reader::placements( array( $unit ) )[ $unit ] ?? null;
			$item   = null === $first ? 0 : $first['item'];
			$course = null === $first ? $course : $first['course'];
		}
		$cycle  = $item > 0 ? (int) ( Reader::cycles( array( $user ), array( $course ) )[ $user . ':' . $course ] ?? 0 ) : 0;
		$reason = '';
		if ( array() === RawReader::existing_users( array( $user ) ) ) {
			$reason = 'deleted_user';
		} elseif ( null === $quiz || UnitType::QUIZ !== $quiz->type ) {
			$reason = 'quiz_missing';
		} elseif ( $item <= 0 ) {
			$reason = 'not_placed';
		} elseif ( $cycle <= 0 ) {
			$reason = 'not_enrolled';
		} elseif ( null === $data['started'] ) {
			$reason = 'no_start';
		}
		if ( '' !== $reason ) {
			if ( null !== $entry && ImportObject::ATTEMPT === $entry->object_type && null !== self::attempt( $entry->object_id ) ) {
				return new LmsWrite( ImportObject::ATTEMPT, $entry->object_id );
			}
			Services::archive()->put( $c->run->id, Schema::SOURCE, Schema::T_ATTEMPTS, $key, max( 0, $user ), max( 0, $course ), ArchiveRepository::ORPHAN, array( 'reason' => $reason ) + $data );
			$this->finding( $c, 'attempt_archived', ImportObject::ATTEMPT, (int) $key, array( 'reason' => $reason ) );
			return new LmsWrite( ImportObject::ARCHIVE, (int) $key );
		}
		$status = match ( (string) $data['status'] ) {
			'attempt_started' => AttemptStatus::OPEN,
			'review_required' => AttemptStatus::NEEDS_REVIEW,
			default => AttemptStatus::GRADED,
		};
		if ( 'timeout' === $data['status'] ) {
			$this->finding( $c, 'attempt_timeout', ImportObject::ATTEMPT, (int) $key );
		}
		$total    = max( 0.0, (float) $data['total'] );
		$earned   = max( 0.0, (float) $data['earned'] );
		$pct      = $total > 0 ? round( min( 100.0, 100 * $earned / $total ), 2 ) : 0.0;
		$settings = Services::quizzes()->settings( $unit );
		$result   = AttemptStatus::GRADED !== $status ? QuizResult::NONE : match ( (string) $data['result'] ) {
			'pass' => QuizResult::PASSED,
			'fail' => QuizResult::FAILED,
			default => $settings->result_of( $pct ),
		};
		$pass    = AttemptRule::consistent_pass( $settings->pass_percent, $result, $pct );
		$started = (string) $data['started'];
		$ended   = AttemptStatus::OPEN === $status ? null : ( $data['ended'] ?? $started );
		$token   = md5( 'tutor:attempt:' . (int) $key );
		$lang    = (string) ( Reader::post_langs( array( (int) $data['quiz'] ), array( Schema::QUIZ, PostTypes::QUIZ ) )[ (int) $data['quiz'] ] ?? '' );
		$rows    = $this->answer_rows( (array) $data['answers'], $unit, $status, 'timeout' === $data['status'] );
		Services::people()->lock( $user );
		if ( QuizResult::PASSED === $result ) {
			Services::progress()->import_progress( $user, $course, new ImportedProgress( ProgressStatus::NOT_STARTED, 0, null, null, array( $item => (string) $ended ), 0 ), $c->actor );
		}
		$existing = Db::row( 'SELECT id FROM %i WHERE token = %s FOR UPDATE', Db::table( 'attempts' ), $token );
		$created  = null === $existing;
		$sql_end  = null === $ended ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $ended );
		$graded   = AttemptStatus::GRADED === $status ? $sql_end : SqlPart::of( 'NULL' );
		if ( ! $created ) {
			$attempt = (int) $existing['id'];
			Db::query( SqlPart::of( 'UPDATE %i SET lang = %s, status = %d, started_at = %s, points = %f, max_points = %f, score_pct = %f, result = %d, pass_percent = NULLIF(%d, -1)', Db::table( 'attempts' ), $lang, $status->value, $started, $earned, $total, $pct, $result->value, $pass ?? -1 )->add( ', submitted_at = ' )->add( $sql_end )->add( ', graded_at = ' )->add( $graded )->add( SqlPart::of( ' WHERE id = %d', $attempt ) ) );
		} else {
			$taken = array_map( 'intval', Db::col( 'SELECT attempt_no FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d ORDER BY attempt_no FOR UPDATE', Db::table( 'attempts' ), $user, $item, $cycle ) );
			$no    = (int) $data['no'];
			if ( in_array( $no, $taken, true ) ) {
				$no = max( $taken ) + 1;
			}
			Db::query(
				SqlPart::of( 'INSERT INTO %i (user_id, item_id, unit_id, course_id, cycle, attempt_no, token, lang, status, started_at, points, max_points, score_pct, result, mode, pass_percent, submitted_at, graded_at) VALUES (%d, %d, %d, %d, %d, %d, %s, %s, %d, %s, %f, %f, %f, %d, 1, NULLIF(%d, -1), ', Db::table( 'attempts' ), $user, $item, $unit, $course, $cycle, $no, $token, $lang, $status->value, $started, $earned, $total, $pct, $result->value, $pass ?? -1 )->add( $sql_end )->add( ', ' )->add( $graded )->add( ')' )
			);
			$attempt = Db::insert_id();
		}
		if ( array() !== $rows ) {
			$values = array();
			foreach ( $rows as $question => $r ) {
				$values[] = SqlPart::of( '(%d, %d, %d, %s, %d, %f, 0, ', $attempt, $question, $r['version'], $r['response'], $r['verdict']->value, $r['points'] )->add( AnswerVerdict::PENDING === $r['verdict'] || null === $ended ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $ended ) )->add( SqlPart::of( ', %d)', $r['flags'] ) );
			}
			Db::query( SqlPart::of( 'INSERT INTO %i (attempt_id, question_id, version_id, response, verdict, points, graded_by, graded_at, flags) VALUES ', Db::table( 'attempt_answers' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE version_id = VALUES(version_id), response = VALUES(response), verdict = VALUES(verdict), points = VALUES(points), graded_at = VALUES(graded_at), flags = VALUES(flags)' ) );
		}
		if ( $created && AttemptStatus::OPEN !== $status ) {
			$events = array( new Event( Verb::ATTEMPT_SUBMITTED, $c->actor, $user, $course, $item, 0, $cycle, $pct, $attempt, (string) $ended ) );
			if ( QuizResult::NONE !== $result ) {
				$events[] = new Event( QuizResult::PASSED === $result ? Verb::PASSED : Verb::FAILED, $c->actor, $user, $course, $item, 0, $cycle, $pct, $attempt, (string) $ended );
			}
			( new EventWriter() )->record( ...$events );
		}
		Services::archive()->delete_key( Schema::SOURCE, Schema::T_ATTEMPTS, $key );
		return new LmsWrite( ImportObject::ATTEMPT, $attempt );
	}

	private function answer_rows( array $answers, int $unit, AttemptStatus $status, bool $timeout ): array {
		$map  = Reader::ledger( 'question', array_map( static fn( array $a ): string => (string) $a['question'], $answers ) );
		$qids = array_values( array_unique( array_values( $map ) ) );
		$info = array();
		if ( array() !== $qids ) {
			foreach ( Db::rows( 'SELECT q.id, q.version_id, q.qtype, v.points, v.answer_key FROM %i q LEFT JOIN %i v ON v.id = q.version_id WHERE q.id IN (' . implode( ',', array_fill( 0, count( $qids ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ), Db::table( 'question_versions' ) ), $qids ) ) as $row ) {
				$info[ (int) $row['id'] ] = $row;
			}
		}
		$options = array();
		if ( array() !== $qids ) {
			foreach ( Db::rows( 'SELECT question_id, uuid, side FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $qids ), '%d' ) ) . ') ORDER BY question_id, position, id', array_merge( array( Db::table( 'question_options' ) ), $qids ) ) as $row ) {
				$options[ (int) $row['question_id'] ][ (int) $row['side'] ][] = (string) $row['uuid'];
			}
		}
		$tutor = array();
		$tq    = array_values( array_unique( array_map( static fn( array $a ): int => (int) $a['question'], $answers ) ) );
		if ( array() !== $tq && RawReader::has_table( Schema::T_ANSWERS ) ) {
			foreach ( RawReader::rows_in( Schema::T_ANSWERS, 'belongs_question_id', $tq, 'answer_order' ) as $a ) {
				$tutor[ (int) $a['belongs_question_id'] ][] = (int) $a['answer_id'];
			}
			foreach ( $tutor as $qid => $list ) {
				$tutor[ $qid ] = array_values( array_unique( $list ) );
			}
		}
		$out = array();
		foreach ( $answers as $a ) {
			$question = $map[ (string) $a['question'] ] ?? 0;
			$row      = $info[ $question ] ?? null;
			if ( null === $row || isset( $out[ $question ] ) ) {
				continue;
			}
			$type     = QuestionType::tryFrom( (int) $row['qtype'] ) ?? QuestionType::ESSAY;
			$key      = QuestionKey::from_json( (string) $row['answer_key'] );
			$position = array_flip( $tutor[ (int) $a['question'] ] ?? array() );
			$given    = RawReader::value( (string) $a['given'] );
			$response = self::response( $type, $key, $given, (string) $a['given'], $position, $options[ $question ] ?? array() );
			if ( null === $a['correct'] && $type->is_manual() ) {
				$verdict = AnswerVerdict::PENDING;
			} elseif ( $type->is_manual() && AttemptStatus::NEEDS_REVIEW === $status && 0.0 === (float) $a['mark'] && 1 !== $a['correct'] ) {
				$verdict = AnswerVerdict::PENDING;
			} else {
				$verdict = 1 === $a['correct'] ? AnswerVerdict::CORRECT : ( (float) $a['mark'] > 0 ? AnswerVerdict::PARTIAL : AnswerVerdict::WRONG );
			}
			$out[ $question ] = array(
				'version'  => (int) $row['version_id'],
				'response' => (string) wp_json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'verdict'  => $verdict,
				'points'   => AnswerVerdict::PENDING === $verdict ? 0.0 : round( max( 0.0, (float) $a['mark'] - (float) $a['minus'] ), 2 ),
				'flags'    => self::FLAG_IMPORTED | ( $timeout ? self::FLAG_TIMEOUT : 0 ),
			);
		}
		if ( AttemptStatus::GRADED === $status ) {
			foreach ( Services::quiz_repo()->questions( $unit, true ) as $q ) {
				$id = (int) $q['id'];
				if ( ! isset( $out[ $id ] ) && (int) ( $q['version_id'] ?? 0 ) > 0 ) {
					$out[ $id ] = array(
						'version'  => (int) $q['version_id'],
						'response' => '{"imported":1}',
						'verdict'  => AnswerVerdict::WRONG,
						'points'   => 0.0,
						'flags'    => self::FLAG_IMPORTED,
					);
				}
			}
		}
		return $out;
	}

	public static function response( QuestionType $type, QuestionKey $key, $given, string $raw, array $position, array $options ): array {
		$out    = array(
			'raw'      => $raw,
			'imported' => 1,
		);
		$left   = $options[0] ?? array();
		$right  = $options[1] ?? array();
		$option = static fn( $answer ): ?string => isset( $position[ (int) $answer ] ) ? ( $left[ $position[ (int) $answer ] ] ?? null ) : null;
		switch ( $type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
				$one = $option( is_array( $given ) ? reset( $given ) : $given );
				if ( null !== $one ) {
					$out['o'] = $one;
				}
				break;
			case QuestionType::MULTIPLE:
			case QuestionType::ORDER:
				$list = array();
				foreach ( is_array( $given ) ? $given : array( $given ) as $answer ) {
					$uuid = $option( $answer );
					if ( null === $uuid ) {
						$list = array();
						break;
					}
					$list[] = $uuid;
				}
				if ( array() !== $list ) {
					$out['o'] = $list;
				}
				break;
			case QuestionType::MATCH:
				$m = array();
				foreach ( array_values( is_array( $given ) ? $given : array() ) as $i => $answer ) {
					$target = isset( $position[ (int) $answer ] ) ? ( $right[ $position[ (int) $answer ] ] ?? null ) : null;
					if ( isset( $left[ $i ] ) && null !== $target ) {
						$m[ $left[ $i ] ] = $target;
					}
				}
				if ( array() !== $m ) {
					$out['m'] = $m;
				}
				break;
			case QuestionType::GAPS:
				$parts = array_values( is_array( $given ) ? $given : array( $given ) );
				$g     = array();
				foreach ( array_values( $key->gaps ) as $i => $gap ) {
					$g[ (string) $gap['uuid'] ] = is_scalar( $parts[ $i ] ?? null ) ? (string) $parts[ $i ] : '';
				}
				$out['g'] = $g;
				break;
			case QuestionType::SHORT:
			case QuestionType::ESSAY:
				$out['t'] = is_scalar( $given ) ? (string) $given : ( is_array( $given ) ? implode( "\n", array_map( 'strval', array_filter( $given, 'is_scalar' ) ) ) : '' );
				break;
			default:
				break;
		}
		return $out;
	}

	private static function attempt( int $id ): ?int {
		$found = Db::value( 'SELECT id FROM %i WHERE id = %d', Db::table( 'attempts' ), $id );
		return null === $found ? null : (int) $found;
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return ImportObject::ATTEMPT !== $entry->object_type || null !== self::attempt( $entry->object_id );
	}

	protected function undo_plan(): array {
		return array(
			array(
				'attempt',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					$attempts = array();
					foreach ( $entries as $entry ) {
						if ( ImportObject::ATTEMPT === $entry->object_type ) {
							$attempts[] = $entry->object_id;
						} else {
							Services::archive()->delete_key( Schema::SOURCE, Schema::T_ATTEMPTS, $entry->source_key );
						}
					}
					MasterStudyQuizzes::delete_attempts( $attempts );
				},
			),
		);
	}
}
