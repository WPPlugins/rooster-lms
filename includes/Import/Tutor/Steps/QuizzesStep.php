<?php

namespace RoosterLMS\Import\Tutor\Steps;

use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\FoldOptions;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizService;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Assessment\ReviewMode;
use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\Group;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\Steps\QuizzesStep as MasterStudyQuizzes;
use RoosterLMS\Import\Tutor\Questions;
use RoosterLMS\Import\Tutor\Reader;
use RoosterLMS\Import\Tutor\Schema;

defined( 'ABSPATH' ) || exit;

final class QuizzesStep extends TutorStep {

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

	public static function questions( array $quiz_posts ): array {
		global $wpdb;
		$quiz_posts = RawReader::ids( $quiz_posts );
		if ( array() === $quiz_posts || ! RawReader::has_table( Schema::T_QUESTIONS ) ) {
			return array( array(), array() );
		}
		$rows = array();
		foreach ( Db::rows( 'SELECT * FROM %i WHERE quiz_id IN (' . implode( ',', array_fill( 0, count( $quiz_posts ), '%d' ) ) . ') ORDER BY quiz_id, question_order, question_id', array_merge( array( $wpdb->prefix . Schema::T_QUESTIONS ), $quiz_posts ) ) as $i => $q ) {
			$rows[ (int) $q['quiz_id'] ][] = array( (int) $q['question_order'], 0, $i, $q );
		}
		if ( RawReader::has_table( Schema::T_CB_USAGE ) ) {
			$linked = Db::rows( 'SELECT u.quiz_id AS usage_quiz, u.content_order, q.* FROM %i u JOIN %i q ON q.question_id = u.question_id WHERE u.quiz_id IN (' . implode( ',', array_fill( 0, count( $quiz_posts ), '%d' ) ) . ') AND ( u.copied_question_id IS NULL OR u.copied_question_id = 0 ) ORDER BY u.content_order, u.id', array_merge( array( $wpdb->prefix . Schema::T_CB_USAGE, $wpdb->prefix . Schema::T_QUESTIONS ), $quiz_posts ) );
			foreach ( $linked as $i => $q ) {
				$quiz = (int) $q['usage_quiz'];
				unset( $q['usage_quiz'], $q['content_order'] );
				$rows[ $quiz ][] = array( (int) ( $linked[ $i ]['content_order'] ?? 0 ), 1, $i, $q );
			}
		}
		$out = array();
		$ids = array();
		foreach ( $rows as $quiz => $list ) {
			usort( $list, static fn( array $a, array $b ): int => array( $a[0], $a[1], $a[2] ) <=> array( $b[0], $b[1], $b[2] ) );
			$seen = array();
			foreach ( $list as $entry ) {
				$qid = (int) $entry[3]['question_id'];
				if ( ! isset( $seen[ $qid ] ) ) {
					$seen[ $qid ]   = true;
					$out[ $quiz ][] = $entry[3];
					$ids[]          = $qid;
				}
			}
		}
		$answers = array();
		$types   = array();
		foreach ( $out as $list ) {
			foreach ( $list as $q ) {
				$types[ (int) $q['question_id'] ] = (string) $q['question_type'];
			}
		}
		foreach ( array_chunk( RawReader::ids( $ids ), RawReader::CHUNK ) as $chunk ) {
			foreach ( Db::rows( 'SELECT * FROM %i WHERE belongs_question_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY belongs_question_id, answer_order, answer_id', array_merge( array( $wpdb->prefix . Schema::T_ANSWERS ), $chunk ) ) as $a ) {
				$qid = (int) $a['belongs_question_id'];
				if ( (string) ( $a['belongs_question_type'] ?? $types[ $qid ] ?? '' ) === ( $types[ $qid ] ?? '' ) ) {
					$answers[ $qid ][] = $a;
				}
			}
		}
		return array( $out, $answers );
	}

	public static function settings( $option ): array {
		$o       = is_array( $option ) ? $option : array();
		$limit   = is_array( $o['time_limit'] ?? null ) ? $o['time_limit'] : array();
		$seconds = RawReader::int( $limit['time_value'] ?? 0 ) * match ( strtolower( RawReader::str( $limit['time_type'] ?? 'minutes' ) ) ) {
			'seconds' => 1,
			'hours' => 3600,
			'days' => 86400,
			'weeks' => 604800,
			default => 60,
		};
		$pass     = $o['passing_grade'] ?? '';
		$pass     = is_scalar( $pass ) && is_numeric( trim( (string) $pass ) ) ? max( 0, min( 100, (int) round( (float) $pass ) ) ) : null;
		$attempts = RawReader::int( $o['attempts_allowed'] ?? 0 );
		$layout   = sanitize_key( RawReader::str( $o['question_layout_view'] ?? '' ) );
		$policy   = in_array( $layout, array( 'single_question', 'question_pagination' ), true ) ? new PolicyValues( delivery: Delivery::SEQUENTIAL, allow_back: true ) : new PolicyValues();
		return array(
			new QuizSettings(
				$pass,
				$attempts > 0 ? min( 65535, $attempts ) : null,
				$seconds > 0 ? min( QuizService::MAX_TIME_LIMIT, $seconds ) : null,
				'rand' === strtolower( RawReader::str( $o['questions_order'] ?? '' ) ),
				false,
				'reveal' === strtolower( RawReader::str( $o['feedback_mode'] ?? '' ) ) ? ReviewMode::FULL : ReviewMode::ANSWERS,
				false,
				policy: $policy
			),
			$seconds > QuizService::MAX_TIME_LIMIT,
		);
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		global $wpdb;
		$groups = array();
		foreach ( Reader::unit_groups( $c->options ) as $home => $row ) {
			if ( 'quiz' === $row['kind'] && $home > self::after_id( $after ) ) {
				$groups[ $home ] = $row['group'];
			}
			if ( count( $groups ) >= $limit ) {
				break;
			}
		}
		if ( array() === $groups ) {
			return array();
		}
		$ids = array();
		foreach ( $groups as $group ) {
			$ids = array_merge( $ids, $group->ids() );
		}
		list( $questions, $answers ) = self::questions( $ids );
		$meta                        = RawReader::post_meta( array_keys( $groups ), array( Schema::M_QUIZ_OPTION ) );
		$posts                       = array();
		foreach ( Db::rows( 'SELECT ID, post_title, post_content, post_author FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $ids ) ) as $row ) {
			$posts[ (int) $row['ID'] ] = $row;
		}
		$out = array();
		foreach ( $groups as $home => $group ) {
			$qs = array();
			$an = array();
			foreach ( $group->ids() as $id ) {
				$qs[ $id ] = $questions[ $id ] ?? array();
				foreach ( $qs[ $id ] as $q ) {
					$an[ (int) $q['question_id'] ] = $answers[ (int) $q['question_id'] ] ?? array();
				}
			}
			$out[ $home ] = array(
				'members'   => $group->members,
				'questions' => $qs,
				'answers'   => $an,
				'option'    => $meta[ $home ][ Schema::M_QUIZ_OPTION ] ?? null,
				'title'     => (string) ( $posts[ $home ]['post_title'] ?? '' ),
				'author'    => (int) ( $posts[ $home ]['post_author'] ?? 0 ),
				'contents'  => array_map( static fn( int $id ): string => sha1( Questions::strip( (string) ( $posts[ $id ]['post_content'] ?? '' ) ) ), array_combine( $group->ids(), $group->ids() ) ),
			);
		}
		return $out;
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		global $wpdb;
		$home = (int) $key;
		$unit = (int) ( Reader::objects( ObjectType::UNIT, array( $home ) )[ $home ] ?? 0 );
		if ( $unit <= 0 ) {
			$this->finding( $c, 'quiz_not_imported', ImportObject::POST, $home );
			return null;
		}
		$members = (array) $data['members'];
		$originals = array();
		foreach ( $members as $post ) {
			$stored             = is_array( $entry?->prev['contents'] ?? null ) ? ( $entry->prev['contents'][ (string) $post ] ?? null ) : null;
			$originals[ $post ] = is_string( $stored ) ? $stored : Questions::strip( (string) Db::value( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post ) );
		}
		$home_qs = (array) ( $data['questions'][ $home ] ?? array() );
		$answers = (array) $data['answers'];
		$blocks  = array();
		$uuid_of = array();
		$unsupp  = array();
		$homes   = array();
		foreach ( $home_qs as $i => $q ) {
			$qid             = (int) $q['question_id'];
			$homes[ $i ]     = $qid;
			$uuid_of[ $qid ] = Questions::uuid( $qid );
			$attrs           = Questions::attrs( $q, (array) ( $answers[ $qid ] ?? array() ) );
			if ( null === $attrs ) {
				$unsupp[ $qid ] = Questions::effective_type( $q );
				continue;
			}
			$blocks[ $home ][] = Questions::block( $attrs );
		}
		foreach ( $members as $post ) {
			if ( $post === $home ) {
				continue;
			}
			$own = (array) ( $data['questions'][ $post ] ?? array() );
			if ( array() !== $own && count( $own ) !== count( $home_qs ) ) {
				$this->finding( $c, 'quiz_translation_differs', ImportObject::UNIT, $unit, array( 'post' => $post ) );
			}
			foreach ( $home_qs as $i => $q ) {
				$qid = (int) $q['question_id'];
				if ( isset( $unsupp[ $qid ] ) ) {
					continue;
				}
				$mine = $own[ $i ] ?? null;
				if ( null !== $mine ) {
					$uuid_of[ (int) $mine['question_id'] ] = $uuid_of[ $qid ];
				}
				$attrs = Questions::attrs( $q, (array) ( $answers[ $qid ] ?? array() ), $mine, null === $mine ? array() : (array) ( $answers[ (int) $mine['question_id'] ] ?? array() ) );
				if ( null !== $attrs ) {
					$blocks[ $post ][] = Questions::block( $attrs );
				}
			}
		}
		list( $settings, $capped ) = self::settings( $data['option'] );
		$draw                      = is_array( $data['option'] ) ? RawReader::int( $data['option']['max_questions_for_answer'] ?? 0 ) : 0;
		$supported                 = count( $blocks[ $home ] ?? array() );
		$subset                    = $draw > 0 && $draw < $supported;
		if ( $subset ) {
			if ( count( $members ) > 1 ) {
				$this->finding( $c, 'quiz_bank_home_language', ImportObject::UNIT, $unit );
			}
			$blocks = array();
		}
		foreach ( $members as $post ) {
			$content = $originals[ $post ];
			if ( array() !== ( $blocks[ $post ] ?? array() ) ) {
				$content = ( '' !== trim( $content ) ? rtrim( $content ) . "\n\n" : '' ) . implode( "\n\n", $blocks[ $post ] );
			}
			Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $content, $post );
			clean_post_cache( $post );
		}
		Services::question_parser()->forget();
		$sync = Services::quiz_sync()->sync_post( $home, $c->actor );
		foreach ( $sync['problems'] ?? array() as $problem ) {
			$this->finding(
				$c,
				'question_problem',
				ImportObject::UNIT,
				$unit,
				array(
					'code'  => $problem->code,
					'index' => $problem->index,
				)
			);
		}
		try {
			Services::quizzes()->update_settings( $unit, $settings, $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'quiz_settings_invalid', ImportObject::UNIT, $unit, array( 'code' => $e->error->value ) );
		}
		if ( $capped ) {
			$this->finding( $c, 'time_limit_capped', ImportObject::UNIT, $unit );
		}
		Services::quiz_repo()->forget();
		$ids = array();
		foreach ( Services::quiz_repo()->questions( $unit, false ) as $q ) {
			$ids[ (string) $q['uuid'] ] = (int) $q['id'];
		}
		foreach ( $unsupp as $qid => $type ) {
			$ids[ $uuid_of[ $qid ] ] = $this->placeholder( $unit, $uuid_of[ $qid ], 1000 + count( $ids ) );
			$this->finding( $c, 'question_placeholder', ImportObject::QUESTION, $qid, array( 'type' => $type ) );
		}
		foreach ( $uuid_of as $qid => $uuid ) {
			if ( isset( $ids[ $uuid ] ) ) {
				$this->put( $c, 'question', (string) $qid, ImportObject::QUESTION, $ids[ $uuid ] );
			}
		}
		$prev = array( 'contents' => array() );
		foreach ( $originals as $post => $content ) {
			$prev['contents'][ (string) $post ] = $content;
		}
		return new LmsWrite( ImportObject::UNIT, $unit, LedgerMode::COPIED, $prev );
	}

	public function finalise( ImportContext $c, array $cursor, float $deadline ): ?array {
		if ( $c->dry_run ) {
			return null;
		}
		$after = (int) ( $cursor['after'] ?? 0 );
		foreach ( Reader::unit_groups( $c->options ) as $home => $row ) {
			if ( 'quiz' !== $row['kind'] || $home <= $after ) {
				continue;
			}
			$option = RawReader::post_meta( array( $home ), array( Schema::M_QUIZ_OPTION ) )[ $home ][ Schema::M_QUIZ_OPTION ] ?? null;
			$draw   = is_array( $option ) ? RawReader::int( $option['max_questions_for_answer'] ?? 0 ) : 0;
			$unit   = (int) ( Reader::objects( ObjectType::UNIT, array( $home ) )[ $home ] ?? 0 );
			if ( $draw > 0 && $unit > 0 ) {
				list( $questions, $answers ) = self::questions( array( $home ) );
				$blocks                      = array();
				$uuids                       = array();
				foreach ( $questions[ $home ] ?? array() as $q ) {
					$attrs = Questions::attrs( $q, (array) ( $answers[ (int) $q['question_id'] ] ?? array() ) );
					if ( null !== $attrs ) {
						$blocks[]                         = Questions::block( $attrs );
						$uuids[ (int) $q['question_id'] ] = (string) $attrs['uuid'];
					}
				}
				if ( $draw < count( $blocks ) ) {
					$this->draw( $c, $home, $unit, $draw, (string) get_post_field( 'post_title', $home, 'raw' ), implode( "\n\n", $blocks ), $uuids );
				}
			}
			$after = $home;
			if ( ! self::in_time( $deadline ) ) {
				return array( 'after' => $after );
			}
		}
		return null;
	}

	private function draw( ImportContext $c, int $home, int $unit, int $draw, string $title, string $content, array $uuids ): void {
		$bank = $this->bank( $c, (string) $home, $title, $content );
		if ( $bank <= 0 ) {
			$this->finding( $c, 'bank_not_created', ImportObject::UNIT, $unit );
			return;
		}
		Services::quiz_repo()->forget();
		$ids = array();
		foreach ( Services::quiz_repo()->questions( $bank, false ) as $q ) {
			$ids[ (string) $q['uuid'] ] = (int) $q['id'];
		}
		Transaction::run(
			function () use ( $c, $uuids, $ids ): void {
				foreach ( $uuids as $qid => $uuid ) {
					if ( isset( $ids[ $uuid ] ) ) {
						$this->put( $c, 'question', (string) $qid, ImportObject::QUESTION, $ids[ $uuid ] );
					}
				}
			}
		);
		try {
			Services::banks()->set_draws(
				$unit,
				array(
					array(
						'bank_unit_id' => $bank,
						'category_id'  => null,
						'count'        => $draw,
					),
				),
				$c->actor
			);
		} catch ( DomainError $e ) {
			$this->finding( $c, 'quiz_draw_invalid', ImportObject::UNIT, $unit, array( 'code' => $e->error->value ) );
		}
	}

	private function placeholder( int $unit, string $uuid, int $position ): int {
		$id = (int) Db::value( 'SELECT id FROM %i WHERE unit_id = %d AND uuid = %s', Db::table( 'questions' ), $unit, $uuid );
		if ( $id > 0 ) {
			return $id;
		}
		Db::query(
			\RoosterLMS\Data\SqlPart::of( 'INSERT INTO %i (uuid, global_uuid, origin_uuid, unit_id, position, qtype, state, is_required) VALUES (', Db::table( 'questions' ) )
				->add( \RoosterLMS\Assessment\Lineage::identity_values( $uuid ) )
				->add( \RoosterLMS\Data\SqlPart::of( ', %d, %d, %d, %d, 0)', $unit, min( 65535, $position ), QuestionType::ESSAY->value, self::PLACEHOLDER_STATE ) )
		);
		$id  = Db::insert_id();
		$key = new QuestionKey( QuestionType::ESSAY, array(), array(), array(), array(), array(), null, new FoldOptions(), false );
		Db::query( 'INSERT INTO %i (question_id, version_no, points, answer_key, key_hash, changes, created_by, created_at) VALUES (%d, 1, 0, %s, %s, 0, 0, %s)', Db::table( 'question_versions' ), $id, $key->to_json(), sha1( $key->to_json() ), Transaction::now() );
		Db::query( 'UPDATE %i SET version_id = %d WHERE id = %d', Db::table( 'questions' ), Db::insert_id(), $id );
		return $id;
	}

	private function bank( ImportContext $c, string $key, string $title, string $content ): int {
		$entry = $c->ledger->get_many( 'quiz_bank', array( $key ) )[ $key ] ?? null;
		$post  = (int) ( $entry->prev['post_id'] ?? 0 );
		$unit  = null !== $entry ? $entry->object_id : 0;
		/* translators: %s: the quiz's title. */
		$name = sprintf( __( '%s (question pool)', 'rooster-lms' ), $title );
		if ( $unit > 0 && array() !== Services::unit_repo()->get_many( array( $unit ) ) && false !== get_post_status( $post ) ) {
			wp_update_post(
				array(
					'ID'           => $post,
					'post_title'   => $name,
					'post_content' => wp_slash( $content ),
				)
			);
		} else {
			$post = (int) wp_insert_post(
				array(
					'post_type'    => PostTypes::QUIZ,
					'post_status'  => 'publish',
					'post_title'   => $name,
					'post_content' => wp_slash( $content ),
				)
			);
			if ( $post <= 0 ) {
				return 0;
			}
			$unit = Services::courses()->ensure_unit_for_post( $post );
			Services::courses()->sync_post_state( $post );
		}
		Services::quizzes()->update_settings( $unit, new QuizSettings( mode: QuizMode::BANK ), $c->actor );
		Services::question_parser()->forget();
		Services::quiz_sync()->sync_post( $post, $c->actor );
		Transaction::run(
			function () use ( $c, $key, $unit, $post ): void {
				$this->put( $c, 'quiz_bank', $key, ImportObject::BANK, $unit, '', LedgerMode::COPIED, array( 'post_id' => $post ) );
			}
		);
		return $unit;
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return array() !== Services::unit_repo()->get_many( array( $entry->object_id ) );
	}

	protected function undo_plan(): array {
		return array(
			array( 'question', static function (): void {} ),
			array(
				'quiz_bank',
				static function ( ImportContext $c, array $entries ): void {
					unset( $c );
					Services::banks()->forget_units( self::object_ids( $entries ) );
					MasterStudyQuizzes::delete_quizzes( self::object_ids( $entries ) );
					foreach ( $entries as $entry ) {
						$post = (int) ( $entry->prev['post_id'] ?? 0 );
						if ( $post > 0 ) {
							wp_delete_post( $post, true );
						}
					}
					Services::banks()->forget();
				},
			),
			array(
				'quiz',
				static function ( ImportContext $c, array $entries ): void {
					global $wpdb;
					unset( $c );
					foreach ( $entries as $entry ) {
						foreach ( (array) ( $entry->prev['contents'] ?? array() ) as $post => $content ) {
							Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, (string) $content, (int) $post );
							clean_post_cache( (int) $post );
						}
					}
					Services::banks()->forget_units( self::object_ids( $entries ) );
					MasterStudyQuizzes::delete_quizzes( self::object_ids( $entries ) );
				},
			),
		);
	}
}
