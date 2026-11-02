<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\AttemptRule;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnDash\LdQuestions;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\MasterStudy\Steps\QuizzesStep as MsQuizzes;
use RoosterLMS\Progress\ImportedProgress;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class AttemptsStep extends LdStep {

	public const ARCHIVE_TABLE = 'attempts';

	public static int $last_read_queries = 0;

	public function key(): string {
		return 'attempts';
	}

	protected function source_type(): string {
		return 'sr';
	}

	protected function object_type(): ImportObject {
		return ImportObject::ATTEMPT;
	}

	private function quiz_posts( ImportContext $c ): array {
		return $this->site( $c )->quiz_posts_by_pro( $c->options );
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$before = $wpdb->num_queries;
		$site   = $this->site( $c );
		$ref_t  = $site->pro( 'statistic_ref' );
		if ( '' === $ref_t ) {
			return array();
		}
		$refs = RawReader::rows( $ref_t, 'statistic_ref_id', self::after_id( $after ), min( $limit, 200 ) );
		if ( array() === $refs ) {
			return array();
		}
		$ids   = array_map( static fn( array $r ): int => (int) $r['statistic_ref_id'], $refs );
		$users = RawReader::ids( array_map( static fn( array $r ): int => (int) $r['user_id'], $refs ) );
		$stats = array();
		$stat  = $site->pro( 'statistic' );
		if ( '' !== $stat ) {
			foreach ( RawReader::rows_in( $stat, 'statistic_ref_id', $ids, 'statistic_ref_id' ) as $row ) {
				$stats[ (int) $row['statistic_ref_id'] ][] = $row;
			}
		}
		$activity = array();
		$result   = array();
		if ( $site->has( LdSite::ACTIVITY_META ) ) {
			$sql = SqlPart::of( 'SELECT activity_id, activity_meta_value FROM %i WHERE activity_meta_key = %s AND activity_meta_value IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ')', array_merge( array( LdSite::full( LdSite::ACTIVITY_META ), 'statistic_ref_id' ), array_map( 'strval', $ids ) ) );
			foreach ( Db::rows( $sql ) as $row ) {
				$activity[ (int) $row['activity_meta_value'] ] = (int) $row['activity_id'];
			}
			if ( array() !== $activity ) {
				$sql = SqlPart::of( "SELECT activity_id, activity_meta_key, activity_meta_value FROM %i WHERE activity_meta_key IN ('percentage', 'pass', 'points', 'total_points', 'timespent', 'started', 'completed')", LdSite::full( LdSite::ACTIVITY_META ) )->add( SqlPart::and_in( 'activity_id', array_values( $activity ) ) );
				foreach ( Db::rows( $sql ) as $row ) {
					$result[ (int) $row['activity_id'] ][ (string) $row['activity_meta_key'] ] = RawReader::value( (string) $row['activity_meta_value'] );
				}
				foreach ( Db::rows( SqlPart::of( 'SELECT activity_id, course_id, activity_started, activity_completed FROM %i WHERE 1 = 1', LdSite::full( LdSite::ACTIVITY ) )->add( SqlPart::and_in( 'activity_id', array_values( $activity ) ) ) ) as $row ) {
					$result[ (int) $row['activity_id'] ]['_row'] = array( (int) $row['course_id'], (int) $row['activity_started'], (int) $row['activity_completed'] );
				}
			}
		}
		$numbers = array();
		$order   = array();
		foreach ( Db::rows( SqlPart::of( 'SELECT statistic_ref_id, user_id, quiz_id, create_time FROM %i WHERE 1 = 1', LdSite::full( $ref_t ) )->add( SqlPart::and_in( 'user_id', $users ) ) ) as $row ) {
			$order[ (int) $row['user_id'] . ':' . (int) $row['quiz_id'] ][] = array( (int) $row['create_time'], (int) $row['statistic_ref_id'] );
		}
		foreach ( $order as $list ) {
			sort( $list );
			foreach ( $list as $n => $pair ) {
				$numbers[ $pair[1] ] = $n + 1;
			}
		}
		$essay_ids = array();
		foreach ( $stats as $list ) {
			foreach ( $list as $row ) {
				$a = json_decode( (string) ( $row['answer_data'] ?? '' ), true );
				if ( is_array( $a ) && isset( $a['graded_id'] ) && (int) $a['graded_id'] > 0 ) {
					$essay_ids[] = (int) $a['graded_id'];
				}
			}
		}
		$essays = array() === $essay_ids ? array() : LdSite::posts( $essay_ids );
		$quiz   = $this->quiz_posts( $c );
		$out    = array();
		foreach ( $refs as $ref ) {
			$id      = (int) $ref['statistic_ref_id'];
			$act     = $activity[ $id ] ?? 0;
			$res     = $result[ $act ] ?? array();
			$answers = array();
			foreach ( $stats[ $id ] ?? array() as $row ) {
				$a         = json_decode( (string) ( $row['answer_data'] ?? '' ), true );
				$essay     = is_array( $a ) && isset( $a['graded_id'] ) ? ( $essays[ (int) $a['graded_id'] ] ?? null ) : null;
				$answers[] = array(
					'pro'     => (int) $row['question_id'],
					'correct' => (int) $row['correct_count'],
					'points'  => (float) $row['points'],
					'time'    => (int) ( $row['question_time'] ?? 0 ),
					'raw'     => (string) ( $row['answer_data'] ?? '' ),
					'essay'   => null === $essay ? null : array(
						'graded' => 'graded' === $essay['status'],
						'text'   => $essay['content'],
					),
				);
			}
			$out[ $id ] = array(
				'user'    => (int) $ref['user_id'],
				'quiz'    => (int) ( $ref['quiz_post_id'] ?? 0 ) > 0 ? (int) $ref['quiz_post_id'] : (int) ( $quiz[ (int) $ref['quiz_id'] ] ?? 0 ),
				'course'  => (int) ( $ref['course_post_id'] ?? 0 ) > 0 ? (int) $ref['course_post_id'] : (int) ( $res['_row'][0] ?? 0 ),
				'time'    => (int) $ref['create_time'],
				'started' => (int) ( $res['_row'][1] ?? 0 ),
				'no'      => $numbers[ $id ] ?? 1,
				'pct'     => isset( $res['percentage'] ) && is_numeric( $res['percentage'] ) ? (float) $res['percentage'] : null,
				'pass'    => isset( $res['pass'] ) && is_scalar( $res['pass'] ) ? (bool) filter_var( $res['pass'], FILTER_VALIDATE_BOOLEAN ) : null,
				'points'  => isset( $res['points'] ) && is_numeric( $res['points'] ) ? (float) $res['points'] : null,
				'total'   => isset( $res['total_points'] ) && is_numeric( $res['total_points'] ) ? (float) $res['total_points'] : null,
				'spent'   => isset( $res['timespent'] ) && is_numeric( $res['timespent'] ) ? (int) round( (float) $res['timespent'] ) : null,
				'answers' => $answers,
			);
		}
		self::$last_read_queries = $wpdb->num_queries - $before;
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$id = $this->attempt( $c, 'sr', $key, md5( 'ld:sr:' . $key ), $data );
		return $id > 0 ? new LmsWrite( ImportObject::ATTEMPT, $id ) : null;
	}

	private function target( ImportContext $c, int $user, int $quiz, int $course ): array {
		$site   = $this->site( $c );
		$groups = LdSite::by_member( $site->quiz_groups( $c->options ) );
		$group  = $groups[ $quiz ] ?? null;
		$unit   = (int) ( LdSite::objects_of( ObjectType::UNIT, array( $quiz ) )[ $quiz ] ?? 0 );
		$out    = array(
			'user'   => $user,
			'course' => 0,
			'unit'   => $unit,
			'item'   => 0,
			'cycle'  => 0,
			'home'   => null === $group ? $quiz : $group->home,
			'lang'   => null === $group ? '' : $group->lang_of( $quiz ),
			'reason' => '',
		);
		if ( array() === RawReader::existing_users( array( $user ) ) ) {
			$out['reason'] = 'deleted_user';
			return $out;
		}
		if ( $unit <= 0 ) {
			$out['reason'] = 'quiz_not_imported';
			return $out;
		}
		$cid = (int) ( $site->course_map( $c->options )[ $course ] ?? 0 );
		if ( $cid <= 0 ) {
			$all = array_map( 'intval', Db::col( 'SELECT DISTINCT course_id FROM %i WHERE unit_id = %d AND state = 1', Db::table( 'items' ), $unit ) );
			$cid = 1 === count( $all ) ? $all[0] : 0;
			if ( count( $all ) > 1 ) {
				$out['reason'] = 'course_ambiguous';
				return $out;
			}
		}
		$out['course'] = $cid;
		$out['item']   = $cid > 0 ? (int) Db::value( 'SELECT id FROM %i WHERE course_id = %d AND unit_id = %d AND state = 1 LIMIT 1', Db::table( 'items' ), $cid, $unit ) : 0;
		$out['cycle']  = $cid > 0 ? (int) Db::value( 'SELECT cycle FROM %i WHERE user_id = %d AND course_id = %d', Db::table( 'enrolments' ), $user, $cid ) : 0;
		if ( $out['item'] <= 0 ) {
			$out['reason'] = 'not_placed';
		} elseif ( $out['cycle'] <= 0 ) {
			$out['reason'] = 'not_enrolled';
		}
		return $out;
	}

	private function attempt( ImportContext $c, string $type, string $key, string $token, array $data ): int {
		global $wpdb;
		$map = $this->target( $c, (int) $data['user'], (int) $data['quiz'], (int) $data['course'] );
		if ( '' !== $map['reason'] ) {
			Services::archive()->put(
				$c->run->id,
				LdSite::SOURCE,
				self::ARCHIVE_TABLE,
				$type . ':' . $key,
				(int) $map['user'],
				(int) $map['course'],
				ArchiveRepository::ORPHAN,
				array(
					'reason'  => $map['reason'],
					'answers' => count( (array) ( $data['answers'] ?? array() ) ),
				)
			);
			$this->totals( $c, array( 'archived_' . $map['reason'] => 1 ) );
			return 0;
		}
		$uuids = array();
		foreach ( (array) ( $data['answers'] ?? array() ) as $a ) {
			$uuids[ LdQuestions::uuid( (int) $map['home'], (int) $a['pro'] ) ] = (int) $a['pro'];
		}
		$questions = array();
		if ( array() !== $uuids ) {
			$rows = Db::rows( 'SELECT q.id, q.uuid, q.version_id, v.points FROM %i q JOIN %i v ON v.id = q.version_id WHERE q.uuid IN (' . implode( ',', array_fill( 0, count( $uuids ), '%s' ) ) . ')', array_merge( array( Db::table( 'questions' ), Db::table( 'question_versions' ) ), array_keys( $uuids ) ) );
			foreach ( $rows as $row ) {
				$questions[ $uuids[ (string) $row['uuid'] ] ] = $row;
			}
		}
		$at      = TimeRules::from_unix( $data['time'] ) ?? (string) ( $c->run->started_at ?? gmdate( 'Y-m-d H:i:s' ) );
		$started = (int) $data['started'] > 0 ? TimeRules::from_unix( $data['started'] ) : ( null !== $data['spent'] && (int) $data['spent'] > 0 && (int) $data['time'] > (int) $data['spent'] ? TimeRules::from_unix( (int) $data['time'] - (int) $data['spent'] ) : $at );
		$rows    = array();
		$earned  = 0.0;
		$max     = 0.0;
		$right   = 0;
		$pending = false;
		foreach ( (array) ( $data['answers'] ?? array() ) as $a ) {
			$q = $questions[ (int) $a['pro'] ] ?? null;
			if ( null === $q ) {
				continue;
			}
			$weight = (float) $q['points'];
			$max   += $weight;
			if ( null !== $a['essay'] ) {
				$graded   = (bool) $a['essay']['graded'];
				$pending  = $pending || ! $graded;
				$verdict  = $graded ? ( (float) $a['points'] > 0 ? AnswerVerdict::CORRECT : AnswerVerdict::WRONG ) : AnswerVerdict::PENDING;
				$response = array(
					't'        => wp_kses_post( (string) $a['essay']['text'] ),
					'imported' => 1,
				);
			} else {
				$verdict  = (int) $a['correct'] > 0 ? AnswerVerdict::CORRECT : AnswerVerdict::WRONG;
				$response = array(
					'raw'      => (string) $a['raw'],
					'imported' => 1,
				);
			}
			$points                 = max( 0.0, min( $weight, (float) $a['points'] ) );
			$earned                += $points;
			$right                 += AnswerVerdict::CORRECT === $verdict ? 1 : 0;
			$rows[ (int) $q['id'] ] = array( (int) $q['version_id'], (string) wp_json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), $verdict, $points, null === $a['essay'] || $a['essay']['graded'] );
		}
		$points = $data['points'] ?? $earned;
		$total  = $data['total'] ?? $max;
		$pct    = $data['pct'] ?? ( $total > 0 ? $points / $total * 100 : ( array() !== $rows ? $right / count( $rows ) * 100 : 0.0 ) );
		$pct    = round( max( 0.0, min( 100.0, (float) $pct ) ), 2 );
		$rule   = Services::quizzes()->settings( (int) $map['unit'] );
		$result = null !== $data['pass'] ? ( $data['pass'] ? QuizResult::PASSED : QuizResult::FAILED ) : $rule->result_of( $pct );
		$status = $pending ? AttemptStatus::NEEDS_REVIEW : AttemptStatus::GRADED;
		$result = $pending ? QuizResult::NONE : $result;
		$pass   = AttemptRule::consistent_pass( $rule->pass_percent, $result, $pct );
		$lang   = Language::normalize( (string) $map['lang'] );
		$id     = (int) Transaction::run(
			static function () use ( $c, $map, $rows, $token, $at, $started, $pct, $result, $status, $points, $total, $lang, $pass, $data, $type, $key ): int {
				global $wpdb;
				$user = (int) $map['user'];
				Services::people()->lock( $user );
				if ( QuizResult::PASSED === $result ) {
					Services::progress()->import_progress( $user, (int) $map['course'], new ImportedProgress( ProgressStatus::NOT_STARTED, 0, null, null, array( (int) $map['item'] => $at ), 0 ), $c->actor );
				}
				$graded   = AttemptStatus::GRADED === $status ? $at : null;
				$existing = Db::value( 'SELECT id FROM %i WHERE token = %s FOR UPDATE', Db::table( 'attempts' ), $token );
				if ( null !== $existing ) {
					$attempt = (int) $existing;
					Db::query( SqlPart::of( 'UPDATE %i SET lang = %s, status = %d, started_at = %s, submitted_at = %s, points = %f, max_points = %f, score_pct = %f, result = %d, pass_percent = NULLIF(%d, -1)', Db::table( 'attempts' ), $lang, $status->value, $started, $at, (float) $points, (float) $total, $pct, $result->value, $pass ?? -1 )->add( null === $graded ? SqlPart::of( ', graded_at = NULL' ) : SqlPart::of( ', graded_at = %s', $graded ) )->add( SqlPart::of( ' WHERE id = %d', $attempt ) ) );
				} else {
					$taken = array_map( 'intval', Db::col( 'SELECT attempt_no FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d FOR UPDATE', Db::table( 'attempts' ), $user, (int) $map['item'], (int) $map['cycle'] ) );
					$no    = max( 1, (int) $data['no'] );
					if ( in_array( $no, $taken, true ) ) {
						$no = max( $taken ) + 1;
					}
					Db::query(
						SqlPart::of(
							'INSERT INTO %i (user_id, item_id, unit_id, course_id, cycle, attempt_no, token, lang, status, started_at, submitted_at, points, max_points, score_pct, result, mode, pass_percent, duration_sec, graded_at) VALUES (%d, %d, %d, %d, %d, %d, %s, %s, %d, %s, %s, %f, %f, %f, %d, 1, NULLIF(%d, -1), NULLIF(%d, -1), ',
							Db::table( 'attempts' ),
							$user,
							(int) $map['item'],
							(int) $map['unit'],
							(int) $map['course'],
							(int) $map['cycle'],
							$no,
							$token,
							$lang,
							$status->value,
							$started,
							$at,
							(float) $points,
							(float) $total,
							$pct,
							$result->value,
							$pass ?? -1,
							null === $data['spent'] ? -1 : (int) $data['spent']
						)->add( null === $graded ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $graded ) )->add( ')' )
					);
					$attempt = Db::insert_id();
				}
				Db::query( 'DELETE FROM %i WHERE attempt_id = %d', Db::table( 'attempt_answers' ), $attempt );
				if ( array() !== $rows ) {
					$values = array();
					foreach ( $rows as $question => $r ) {
						$values[] = SqlPart::of( '(%d, %d, %d, %s, %d, %f, 0, ', $attempt, (int) $question, (int) $r[0], $r[1], $r[2]->value, (float) $r[3] )->add( $r[4] ? SqlPart::of( '%s', $at ) : SqlPart::of( 'NULL' ) )->add( ', 1)' );
					}
					Db::query( SqlPart::of( 'INSERT INTO %i (attempt_id, question_id, version_id, response, verdict, points, graded_by, graded_at, flags) VALUES ', Db::table( 'attempt_answers' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
				Services::archive()->delete_key( LdSite::SOURCE, self::ARCHIVE_TABLE, $type . ':' . $key );
				return $attempt;
			}
		);
		$this->totals(
			$c,
			array(
				'answers'         => count( $rows ),
				'pending_grading' => $pending ? 1 : 0,
				'passed'          => QuizResult::PASSED === $result ? 1 : 0,
			)
		);
		if ( count( $rows ) < count( (array) ( $data['answers'] ?? array() ) ) ) {
			$this->finding( $c, 'answer_question_missing', ImportObject::ATTEMPT, $id, array( 'count' => count( (array) $data['answers'] ) - count( $rows ) ) );
		}
		return $id;
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		global $wpdb;
		$after = (int) ( $cursor['after'] ?? 0 );
		do {
			$rows = Db::rows( 'SELECT umeta_id, user_id, meta_value FROM %i WHERE meta_key = %s AND umeta_id > %d ORDER BY umeta_id LIMIT 50', $wpdb->usermeta, '_sfwd-quizzes', $after );
			if ( array() === $rows ) {
				return null;
			}
			foreach ( $rows as $row ) {
				$after = (int) $row['umeta_id'];
				$user  = (int) $row['user_id'];
				$list  = RawReader::value( (string) $row['meta_value'] );
				foreach ( is_array( $list ) ? $list : array() as $index => $q ) {
					if ( ! is_array( $q ) || RawReader::int( $q['statistic_ref_id'] ?? 0 ) > 0 || RawReader::int( $q['quiz'] ?? 0 ) <= 0 ) {
						continue;
					}
					$key   = $user . ':' . (int) $index;
					$data  = array(
						'user'    => $user,
						'quiz'    => RawReader::int( $q['quiz'] ),
						'course'  => RawReader::int( $q['course'] ?? 0 ),
						'time'    => RawReader::int( $q['completed'] ?? ( $q['time'] ?? 0 ) ),
						'started' => RawReader::int( $q['started'] ?? 0 ),
						'no'      => (int) $index + 1,
						'pct'     => isset( $q['percentage'] ) && is_numeric( $q['percentage'] ) ? (float) $q['percentage'] : null,
						'pass'    => isset( $q['pass'] ) ? (bool) $q['pass'] : null,
						'points'  => isset( $q['points'] ) && is_numeric( $q['points'] ) ? (float) $q['points'] : null,
						'total'   => isset( $q['total_points'] ) && is_numeric( $q['total_points'] ) ? (float) $q['total_points'] : null,
						'spent'   => isset( $q['timespent'] ) && is_numeric( $q['timespent'] ) ? (int) round( (float) $q['timespent'] ) : null,
						'answers' => array(),
					);
					$sum   = self::checksum( $data );
					$entry = self::entry( $c, 'qz', $key );
					if ( null !== $entry && $entry->checksum === $sum ) {
						continue;
					}
					$id = (int) Transaction::run( fn(): int => $this->attempt( $c, 'qz', $key, md5( 'ld:qz:' . $key ), $data ) );
					if ( $id > 0 ) {
						self::put( $c, 'qz', $key, ImportObject::ATTEMPT, $id, $sum );
						$this->totals( $c, array( 'without_statistics' => 1 ) );
					}
				}
			}
		} while ( self::in_time( $deadline ) );
		return array( 'after' => $after );
	}

	protected function undo_phases( ImportContext $c ): array {
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::ATTEMPT,
				null,
				$cur,
				$deadline,
				static function ( array $entries ): array {
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					MsQuizzes::delete_attempts( $ids );
					return $ids;
				},
				500
			),
			static function ( array $cur, float $deadline ) use ( $c ): ?array {
				do {
					if ( 0 === Services::archive()->delete_run_table( $c->run->id, LdSite::SOURCE, self::ARCHIVE_TABLE, 1000 ) ) {
						return null;
					}
				} while ( microtime( true ) < $deadline );
				return $cur + array( 'more' => 1 );
			},
		);
	}
}
