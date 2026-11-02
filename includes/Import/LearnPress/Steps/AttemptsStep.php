<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\AttemptRule;
use RoosterLMS\Assessment\AttemptStatus;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuizResult;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\I18n\Language;
use RoosterLMS\Import\ArchiveRepository;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Maps;
use RoosterLMS\Import\LearnPress\Questions;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\Lms\TimeRules;
use RoosterLMS\Import\Lms\VideoSource;
use RoosterLMS\Import\MasterStudy\Steps\QuizzesStep as MsQuizzes;

defined( 'ABSPATH' ) || exit;

final class AttemptsStep extends LpStep {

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
		$rows = Reader::user_items_page( Reader::QUIZ, self::after_id( $after ), $limit );
		if ( array() === $rows ) {
			return array();
		}
		$parents = Reader::user_items( array_map( static fn( array $r ): int => (int) $r['parent'], $rows ) );
		$results = Reader::results( array_keys( $rows ) );
		$out     = array();
		foreach ( $rows as $id => $row ) {
			$parent     = $parents[ $row['parent'] ] ?? null;
			$out[ $id ] = array(
				'row'     => $row,
				'course'  => null !== $parent && Reader::COURSE === $parent['type'] ? $parent['item'] : $row['ref'],
				'results' => $results[ $id ] ?? array(),
			);
		}
		return $out;
	}

	private static function map( array $data ): array {
		$row    = $data['row'];
		$user   = (int) $row['user'];
		$course = Maps::courses( array( (int) $data['course'] ) )[ (int) $data['course'] ] ?? 0;
		$unit   = Maps::units( array( (int) $row['item'] ) )[ (int) $row['item'] ] ?? 0;
		$item   = $course > 0 ? ( Maps::items( array( $course ) )[ $course . ':' . $unit ] ?? 0 ) : 0;
		$enrol  = $course > 0 ? ( Maps::enrolments( array( $user ), array( $course ) )[ $user . ':' . $course ] ?? null ) : null;
		$cycle  = null === $enrol ? 0 : $enrol['cycle'];
		if ( null !== $enrol && $row['parent'] > 0 ) {
			$periods = array();
			foreach ( Reader::user_items_of( array( $user ), array( Reader::COURSE ) )[ $user ] ?? array() as $period ) {
				if ( ( Maps::courses( array( (int) $period['item'] ) )[ (int) $period['item'] ] ?? 0 ) === $course ) {
					$periods[] = (int) $period['id'];
				}
			}
			$at    = array_search( (int) $row['parent'], $periods, true );
			$cycle = false === $at ? $cycle : min( $cycle, (int) $at + 1 );
		}
		$reason = $course <= 0 ? 'course_missing' : ( $unit <= 0 ? 'quiz_missing' : ( $item <= 0 ? 'not_placed' : ( null === $enrol ? 'not_enrolled' : '' ) ) );
		return array(
			'user'   => $user,
			'course' => $course,
			'unit'   => $unit,
			'item'   => $item,
			'cycle'  => max( 1, $cycle ),
			'lang'   => Language::normalize( Maps::langs( array( (int) $row['item'] ) )[ (int) $row['item'] ] ?? '' ),
			'reason' => $reason,
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$row = $data['row'];
		if ( array() === RawReader::existing_users( array( (int) $row['user'] ) ) ) {
			$this->totals( $c, array( 'deleted_user' => 1 ) );
			return null;
		}
		$results = (array) $data['results'];
		if ( array() === $results && 'completed' !== $row['status'] ) {
			$this->totals( $c, array( 'attempt_in_progress' => 1 ) );
			return null;
		}
		$map = self::map( $data );
		if ( '' !== $map['reason'] ) {
			Services::archive()->put( $c->run->id, Reader::SOURCE, Reader::USER_ITEMS, 'ui:' . $key, $map['user'], $map['course'], ArchiveRepository::ORPHAN, array( 'reason' => $map['reason'], 'row' => $row, 'results' => $results ) );
			$archive = (int) Db::value( 'SELECT id FROM %i WHERE source_lms = %s AND source_table = %s AND source_key = %s', Db::table( 'import_archive' ), Reader::SOURCE, Reader::USER_ITEMS, 'ui:' . $key );
			$this->put( $c, 'attempt_orphan', $key, ImportObject::ARCHIVE, $archive, self::checksum( $data ) );
			$this->totals( $c, array( 'archived_' . $map['reason'] => 1 ) );
			return null;
		}
		$pinned = self::pinned( $map['unit'] );
		$start  = TimeRules::from_utc( $row['start'] );
		$end    = TimeRules::from_utc( $row['end'] );
		if ( null === $start ) {
			$start = $end ?? (string) ( Maps::enrolments( array( $map['user'] ), array( $map['course'] ) )[ $map['user'] . ':' . $map['course'] ]['enrolled_at'] ?? gmdate( 'Y-m-d H:i:s' ) );
			$this->finding( $c, 'attempt_date_estimated', ImportObject::ATTEMPT, (int) $key );
		}
		$end = $end ?? $start;
		if ( array() === $results ) {
			$results = array(
				array(
					'id'     => 0,
					'result' => array( 'pass' => 'passed' === $row['graduation'] ? 1 : 0 ),
				),
			);
		}
		$qposts = array();
		foreach ( $results as $result ) {
			$qposts = array_merge( $qposts, array_map( 'intval', array_keys( self::answered( $result['result'] ) ) ) );
		}
		$qdata  = QuizzesStep::question_data( $qposts );
		$qindex = Reader::index( Reader::groups( Reader::QUESTION, Reader::QUESTION, array( 'include_drafts' => true ) ) );
		$last   = 0;
		foreach ( $results as $n => $result ) {
			$token = md5( 'learnpress:' . ( $result['id'] > 0 ? 'res:' . $result['id'] : 'ui:' . $key ) );
			$id    = $this->attempt( $map, $token, $n + 1, $start, $end, (array) $result['result'], $pinned, $qdata, $qindex );
			if ( $result['id'] > 0 ) {
				$this->put( $c, 'res', (string) $result['id'], ImportObject::ATTEMPT, $id, self::checksum( $result ) );
			}
			$last = $id;
		}
		if ( count( $results ) > 1 ) {
			$this->totals( $c, array( 'attempts_shared_dates' => count( $results ) - 1 ) );
		}
		Services::archive()->delete_key( Reader::SOURCE, Reader::USER_ITEMS, 'ui:' . $key );
		return new LmsWrite( ImportObject::ATTEMPT, $last );
	}

	private static function answered( array $result ): array {
		$list = is_array( $result['questions'] ?? null ) ? $result['questions'] : ( is_array( $result['answered'] ?? null ) ? $result['answered'] : array() );
		$out  = array();
		foreach ( $list as $question => $info ) {
			if ( (int) $question > 0 ) {
				$out[ (int) $question ] = is_array( $info ) && ( array_key_exists( 'answered', $info ) || array_key_exists( 'correct', $info ) ) ? $info : array( 'answered' => $info );
			}
		}
		return $out;
	}

	private static function pinned( int $unit ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT q.id, q.uuid, q.state, v.id AS version, v.points, v.answer_key FROM %i q JOIN %i v ON v.id = q.version_id WHERE q.unit_id = %d ORDER BY q.position, q.id', Db::table( 'questions' ), Db::table( 'question_versions' ), $unit ) as $row ) {
			$out[ (string) $row['uuid'] ] = array(
				'id'      => (int) $row['id'],
				'version' => (int) $row['version'],
				'points'  => (float) $row['points'],
				'key'     => QuestionKey::from_json( (string) $row['answer_key'] ),
				'state'   => (int) $row['state'],
			);
		}
		return $out;
	}

	private function attempt( array $map, string $token, int $no, string $start, string $end, array $result, array $pinned, array $qdata, array $qindex ): int {
		global $wpdb;
		$rows = array();
		$max  = 0.0;
		$got  = 0.0;
		foreach ( self::answered( $result ) as $post => $info ) {
			$home = isset( $qindex[ $post ] ) ? $qindex[ $post ]->home : (int) $post;
			$q    = $pinned[ Questions::question( $home ) ] ?? null;
			if ( null === $q || isset( $rows[ $q['id'] ] ) ) {
				continue;
			}
			$own      = $qdata[ $post ] ?? array();
			$blanks   = array();
			$answers  = (array) ( $own['answers'] ?? array() );
			if ( isset( $answers[0] ) ) {
				$blanks = Questions::passage( (string) $answers[0]['title'], (array) ( $own['blanks'][ (int) $answers[0]['id'] ] ?? array() ) )['ids'];
			}
			$response = Questions::response( $q['key'], $home, $info['answered'] ?? '', $answers, $blanks );
			if ( 2 === $q['state'] ) {
				$rows[ $q['id'] ] = array( $q['version'], $response, AnswerVerdict::RECORDED, 0.0 );
				continue;
			}
			$right            = ! empty( $info['correct'] );
			$points           = isset( $info['mark'] ) && is_numeric( $info['mark'] ) ? (float) $info['mark'] : ( $right ? $q['points'] : 0.0 );
			$rows[ $q['id'] ] = array( $q['version'], $response, $right ? AnswerVerdict::CORRECT : AnswerVerdict::WRONG, round( max( 0.0, $points ), 2 ) );
		}
		foreach ( $pinned as $q ) {
			if ( 2 === $q['state'] ) {
				continue;
			}
			$max += $q['points'];
			if ( ! isset( $rows[ $q['id'] ] ) ) {
				$rows[ $q['id'] ] = array( $q['version'], array( 'imported' => 1 ), AnswerVerdict::WRONG, 0.0 );
			}
			$got += (float) $rows[ $q['id'] ][3];
		}
		$max    = isset( $result['mark'] ) && is_numeric( $result['mark'] ) ? (float) $result['mark'] : $max;
		$points = isset( $result['user_mark'] ) && is_numeric( $result['user_mark'] ) ? (float) $result['user_mark'] : $got;
		$pct    = isset( $result['result'] ) && is_numeric( $result['result'] ) ? round( max( 0.0, min( 100.0, (float) $result['result'] ) ), 2 ) : ( $max > 0 ? round( $points / $max * 100, 2 ) : null );
		$passed = isset( $result['pass'] ) ? RawReader::flag( $result['pass'] ) || 1 === (int) $result['pass'] : null;
		$res    = null === $passed ? ( null === $pct ? QuizResult::NONE : Services::quizzes()->settings( $map['unit'] )->result_of( (float) $pct ) ) : ( $passed ? QuizResult::PASSED : QuizResult::FAILED );
		$pass   = AttemptRule::consistent_pass( Services::quizzes()->settings( $map['unit'] )->pass_percent, $res, $pct );
		$spent  = VideoSource::duration( $result['time_spend'] ?? '' );
		$id     = (int) Db::value( 'SELECT id FROM %i WHERE token = %s FOR UPDATE', Db::table( 'attempts' ), $token );
		$values = array(
			'lang'         => $map['lang'],
			'status'       => AttemptStatus::GRADED->value,
			'started_at'   => $start,
			'submitted_at' => $end,
			'points'       => round( $points, 2 ),
			'max_points'   => round( $max, 2 ),
			'score_pct'    => $pct,
			'result'       => $res->value,
			'duration_sec' => $spent,
			'graded_at'    => $end,
			'pass_percent' => $pass,
		);
		if ( $id > 0 ) {
			$wpdb->update( Db::table( 'attempts' ), $values, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
		} else {
			$taken = array_map( 'intval', Db::col( 'SELECT attempt_no FROM %i WHERE user_id = %d AND item_id = %d AND cycle = %d ORDER BY attempt_no FOR UPDATE', Db::table( 'attempts' ), $map['user'], $map['item'], $map['cycle'] ) );
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table, inside the item's transaction.
				Db::table( 'attempts' ),
				$values + array(
					'user_id'    => $map['user'],
					'item_id'    => $map['item'],
					'unit_id'    => $map['unit'],
					'course_id'  => $map['course'],
					'cycle'      => $map['cycle'],
					'attempt_no' => in_array( $no, $taken, true ) ? max( $taken ) + 1 : $no,
					'token'      => $token,
					'mode'       => 1,
				)
			);
			$id = (int) $wpdb->insert_id;
		}
		Db::query( 'DELETE FROM %i WHERE attempt_id = %d', Db::table( 'attempt_answers' ), $id );
		$position = 0;
		foreach ( $rows as $question => $answer ) {
			Db::query( 'INSERT INTO %i (attempt_id, question_id, version_id, response, verdict, points, graded_by, graded_at, position, flags) VALUES (%d, %d, %d, %s, %d, %f, 0, %s, %d, 1)', Db::table( 'attempt_answers' ), $id, (int) $question, (int) $answer[0], (string) wp_json_encode( $answer[1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), $answer[2]->value, (float) $answer[3], $end, ++$position );
		}
		return $id;
	}

	protected function undo_plan(): array {
		$delete = static function ( ImportContext $c, array $entries ): array {
			$ids = array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
			MsQuizzes::delete_attempts( $ids );
			return $ids;
		};
		return array(
			array( 'res', ImportObject::ATTEMPT, $delete ),
			array( 'attempt', ImportObject::ATTEMPT, $delete ),
			array(
				'attempt_orphan',
				ImportObject::ARCHIVE,
				static function ( ImportContext $c, array $entries ): array {
					foreach ( $entries as $entry ) {
						Services::archive()->delete_key( Reader::SOURCE, Reader::USER_ITEMS, 'ui:' . $entry->source_key );
					}
					return array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
				},
			),
		);
	}
}
