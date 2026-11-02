<?php

namespace RoosterLMS\Import\LearnPress\Steps;

use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\FoldOptions;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizService;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LearnPress\Questions;
use RoosterLMS\Import\LearnPress\Reader;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\QuestionMapper;

defined( 'ABSPATH' ) || exit;

final class QuizzesStep extends LpStep {

	public const QUIZ_META = array( '_lp_duration', '_lp_passing_grade', '_lp_retake_count', '_lp_review', '_lp_show_correct_review', '_lp_random_mode', '_lp_pagination', '_lp_instant_check', '_lp_negative_marking', '_lp_minus_skip_questions', '_lp_minus_points' );

	public const QUESTION_META = array( '_lp_type', '_lp_mark', '_lp_explanation', '_lp_hint' );

	public const PLACEHOLDER_STATE = 2;

	public function key(): string {
		return 'quizzes';
	}

	protected function source_type(): string {
		return 'quiz';
	}

	protected function object_type(): ImportObject {
		return ImportObject::UNIT;
	}

	public static function question_data( array $posts ): array {
		$rows    = Reader::posts( $posts );
		$meta    = Reader::meta( $posts, self::QUESTION_META );
		$answers = Reader::answers( $posts );
		$ids     = array();
		foreach ( $answers as $list ) {
			foreach ( $list as $answer ) {
				$ids[] = $answer['id'];
			}
		}
		$blanks = Reader::blanks( $ids );
		$out    = array();
		foreach ( $rows as $id => $row ) {
			$m          = $meta[ $id ] ?? array();
			$out[ $id ] = array(
				'title'       => $row['title'],
				'content'     => $row['content'],
				'type'        => strtolower( RawReader::str( $m['_lp_type'] ?? '' ) ),
				'mark'        => RawReader::str( $m['_lp_mark'] ?? '' ),
				'explanation' => RawReader::str( $m['_lp_explanation'] ?? '' ),
				'hint'        => RawReader::str( $m['_lp_hint'] ?? '' ),
				'answers'     => $answers[ $id ] ?? array(),
				'blanks'      => array_intersect_key( $blanks, array_flip( array_map( static fn( array $a ): int => $a['id'], $answers[ $id ] ?? array() ) ) ),
			);
		}
		return $out;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$page = self::page( Reader::groups( Reader::QUIZ, PostTypes::QUIZ, $this->opts( $c ) ), $after, $limit );
		if ( array() === $page ) {
			return array();
		}
		$ids = array();
		foreach ( $page as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		$lists  = Reader::quiz_questions( $ids );
		$qposts = array();
		foreach ( $lists as $list ) {
			$qposts = array_merge( $qposts, $list );
		}
		$qindex = Reader::index( Reader::groups( Reader::QUESTION, Reader::QUESTION, array( 'include_drafts' => true ) ) );
		$homes  = array();
		foreach ( $qposts as $q ) {
			$homes[] = isset( $qindex[ $q ] ) ? $qindex[ $q ]->home : $q;
		}
		$qdata = self::question_data( array_merge( $qposts, $homes ) );
		$meta  = Reader::meta( array_keys( $page ), self::QUIZ_META );
		$out   = array();
		foreach ( $page as $home => $group ) {
			$per_post = array();
			foreach ( $group->members as $id ) {
				$list = array();
				foreach ( $lists[ $id ] ?? array() as $q ) {
					$list[] = array(
						'post' => $q,
						'home' => isset( $qindex[ $q ] ) ? $qindex[ $q ]->home : $q,
					);
				}
				$per_post[ (int) $id ] = $list;
			}
			$questions = array();
			foreach ( $per_post as $list ) {
				foreach ( $list as $q ) {
					$questions[ $q['post'] ] = $qdata[ $q['post'] ] ?? null;
					$questions[ $q['home'] ] = $qdata[ $q['home'] ] ?? null;
				}
			}
			ksort( $questions );
			$out[ $home ] = array(
				'members'   => $group->members,
				'lists'     => $per_post,
				'questions' => $questions,
				'meta'      => $meta[ $home ] ?? array(),
			);
		}
		return $out;
	}

	public static function settings( array $m ): array {
		$notes   = array();
		$pass    = $m['_lp_passing_grade'] ?? '';
		$pass    = is_scalar( $pass ) && is_numeric( trim( (string) $pass ) ) ? max( 0, min( 100, (int) round( (float) $pass ) ) ) : null;
		$retakes = $m['_lp_retake_count'] ?? '';
		$retakes = is_scalar( $retakes ) && is_numeric( trim( (string) $retakes ) ) ? (int) $retakes : 0;
		$max     = $retakes < 0 ? null : min( 65535, $retakes + 1 );
		$seconds = Reader::seconds( $m['_lp_duration'] ?? '' );
		if ( null !== $seconds && $seconds > QuizService::MAX_TIME_LIMIT ) {
			$notes[] = 'time_limit_capped';
			$seconds = QuizService::MAX_TIME_LIMIT;
		}
		$review = Reader::yes( $m['_lp_review'] ?? '' ) ? ( Reader::yes( $m['_lp_show_correct_review'] ?? '' ) ? ReviewMode::FULL : ReviewMode::ANSWERS ) : ReviewMode::SCORE;
		$per    = RawReader::int( $m['_lp_pagination'] ?? 0 );
		$policy = 1 === $per ? new PolicyValues( delivery: Delivery::SEQUENTIAL, allow_back: true ) : new PolicyValues();
		if ( $per > 1 ) {
			$notes[] = 'pagination_as_one_page';
		}
		if ( Reader::yes( $m['_lp_instant_check'] ?? '' ) ) {
			$notes[] = 'instant_check_not_imported';
		}
		if ( Reader::yes( $m['_lp_negative_marking'] ?? '' ) ) {
			$notes[] = 'negative_marking_not_imported';
		}
		if ( Reader::yes( $m['_lp_minus_skip_questions'] ?? '' ) ) {
			$notes[] = 'minus_skip_not_imported';
		}
		return array(
			new QuizSettings( $pass, $max, $seconds, Reader::yes( $m['_lp_random_mode'] ?? '' ), false, $review, 1 !== $max, policy: $policy ),
			$notes,
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		$unit_entry = $this->entry( $c, 'unit', $key );
		$unit       = null === $unit_entry ? null : ( Services::unit_repo()->get_many( array( $unit_entry->object_id ) )[ $unit_entry->object_id ] ?? null );
		if ( null === $unit ) {
			$this->finding( $c, 'quiz_not_in_course', ImportObject::POST, (int) $key );
			return null;
		}
		$questions   = (array) $data['questions'];
		$unsupported = array();
		$notes       = array();
		foreach ( (array) $data['lists'] as $post => $list ) {
			$blocks = array();
			$seen   = array();
			foreach ( $list as $q ) {
				$own  = $questions[ $q['post'] ] ?? null;
				$base = $questions[ $q['home'] ] ?? $own;
				if ( null === $own || null === $base ) {
					$this->finding( $c, 'question_missing', ImportObject::POST, (int) $q['post'], array( 'quiz' => (int) $key ) );
					continue;
				}
				if ( isset( $seen[ $q['home'] ] ) ) {
					continue;
				}
				$seen[ $q['home'] ] = true;
				$built              = Questions::attrs( (int) $q['home'], $own, $base );
				if ( null === $built['attrs'] ) {
					$unsupported[ (int) $q['home'] ] = sanitize_key( (string) $base['type'] );
					continue;
				}
				foreach ( $built['notes'] as $note ) {
					$notes[ $note . ':' . $q['home'] ] = array( $note, (int) $q['home'] );
				}
				$blocks[] = Questions::block( $built['attrs'] );
			}
			$this->content( $c, (int) $post, $blocks );
		}
		Services::question_parser()->forget();
		$sync = Services::quiz_sync()->sync_post( (int) $key, $c->actor );
		foreach ( (array) ( $sync['problems'] ?? array() ) as $problem ) {
			$this->finding(
				$c,
				'question_problem',
				ImportObject::UNIT,
				$unit->id,
				array(
					'code'  => $problem->code,
					'index' => $problem->index,
				)
			);
		}
		list( $settings, $more ) = self::settings( (array) $data['meta'] );
		try {
			Services::quizzes()->update_settings( $unit->id, $settings, $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'quiz_settings_invalid', ImportObject::UNIT, $unit->id, array( 'code' => $e->error->value ) );
		}
		foreach ( $more as $note ) {
			$this->finding( $c, $note, ImportObject::UNIT, $unit->id );
		}
		foreach ( $notes as list( $note, $question ) ) {
			$this->finding( $c, $note, ImportObject::QUESTION, $question, array( 'quiz' => (int) $key ) );
		}
		$position = 1000;
		foreach ( $unsupported as $home => $type ) {
			$this->finding( $c, 'question_unsupported', ImportObject::QUESTION, $home, array( 'type' => $type ) );
			$id = self::placeholder( $unit->id, $home, ++$position );
			$this->put( $c, 'placeholder', $key . ':' . $home, ImportObject::QUESTION, $id, $type );
		}
		$this->totals(
			$c,
			array(
				'questions'    => (int) ( $sync['questions'] ?? 0 ),
				'placeholders' => count( $unsupported ),
			)
		);
		Services::quiz_repo()->forget();
		Services::quizzes()->forget();
		return new LmsWrite( ImportObject::UNIT, $unit->id );
	}

	private function content( ImportContext $c, int $post, array $blocks ): void {
		global $wpdb;
		$current = Db::value( 'SELECT post_content FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $post );
		if ( null === $current ) {
			return;
		}
		$entry    = $this->entry( $c, 'quiz_content', (string) $post );
		$original = null !== $entry && is_string( $entry->prev['post_content'] ?? null ) ? $entry->prev['post_content'] : QuestionMapper::strip( (string) $current );
		$content  = array() === $blocks ? $original : ( '' !== trim( $original ) ? rtrim( $original ) . "\n\n" : '' ) . implode( "\n\n", $blocks );
		if ( $content !== (string) $current ) {
			Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $content, $post );
			clean_post_cache( $post );
		}
		if ( null === $entry ) {
			$this->put( $c, 'quiz_content', (string) $post, ImportObject::LP_CONTENT, $post, 'quiz', LedgerMode::ADOPTED, array( 'post_content' => (string) $current ) );
		}
	}

	public static function placeholder( int $unit, int $home, int $position ): int {
		$uuid = Questions::question( $home );
		$id   = (int) Db::value( 'SELECT id FROM %i WHERE unit_id = %d AND uuid = %s', Db::table( 'questions' ), $unit, $uuid );
		if ( $id > 0 ) {
			return $id;
		}
		$now = Transaction::now();
		Db::query(
			\RoosterLMS\Data\SqlPart::of( 'INSERT INTO %i (uuid, global_uuid, origin_uuid, unit_id, position, qtype, state) VALUES (', Db::table( 'questions' ) )
				->add( \RoosterLMS\Assessment\Lineage::identity_values( $uuid ) )
				->add( \RoosterLMS\Data\SqlPart::of( ', %d, %d, %d, %d)', $unit, min( 65535, $position ), QuestionType::ESSAY->value, self::PLACEHOLDER_STATE ) )
		);
		$id  = Db::insert_id();
		$key = new QuestionKey( QuestionType::ESSAY, array(), array(), array(), array(), array(), null, new FoldOptions(), false );
		Db::query( 'INSERT INTO %i (question_id, version_no, points, answer_key, key_hash, changes, created_by, created_at) VALUES (%d, 1, 0, %s, %s, 0, 0, %s)', Db::table( 'question_versions' ), $id, $key->to_json(), $key->hash( 0.0 ), $now );
		Db::query( 'UPDATE %i SET version_id = %d WHERE id = %d', Db::table( 'questions' ), Db::insert_id(), $id );
		return $id;
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return array() !== Services::unit_repo()->get_many( array( $entry->object_id ) );
	}

	protected function undo_plan(): array {
		return array(
			array(
				'placeholder',
				ImportObject::QUESTION,
				static function ( ImportContext $c, array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					if ( array() !== $ids ) {
						$used = array_map( 'intval', Db::col( SqlPart::of( 'SELECT DISTINCT question_id FROM %i WHERE 1 = 1', Db::table( 'attempt_answers' ) )->add( SqlPart::and_in( 'question_id', $ids ) ) ) );
						$free = array_values( array_diff( $ids, $used ) );
						if ( array() !== $free ) {
							Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'question_versions' ) )->add( SqlPart::and_in( 'question_id', $free ) ) );
							Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'questions' ) )->add( SqlPart::and_in( 'id', $free ) ) );
							\RoosterLMS\Domain\Uses::questions_deleted( $free );
						}
					}
					Services::quiz_repo()->forget();
					return $ids;
				},
			),
			array(
				'quiz_content',
				ImportObject::LP_CONTENT,
				static fn( ImportContext $c, array $entries ): array => ContentStep::restore( $entries ),
			),
			array( 'quiz', ImportObject::UNIT, static fn( ImportContext $c, array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) ),
		);
	}
}
