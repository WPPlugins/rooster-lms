<?php

namespace RoosterLMS\Import\LearnDash\Steps;

use RoosterLMS\Assessment\Delivery;
use RoosterLMS\Assessment\PolicyValues;
use RoosterLMS\Assessment\QuizMode;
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
use RoosterLMS\Import\LearnDash\LdQuestions;
use RoosterLMS\Import\LearnDash\LdSite;
use RoosterLMS\Import\LearnDash\LdStep;
use RoosterLMS\Import\LedgerEntry;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\Lms\LmsWrite;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\Steps\QuizzesStep as MsQuizzes;

defined( 'ABSPATH' ) || exit;

final class QuizzesStep extends LdStep {

	public function key(): string {
		return 'quizzes';
	}

	protected function source_type(): string {
		return 'quiz';
	}

	protected function object_type(): ImportObject {
		return ImportObject::UNIT;
	}

	protected function read( ImportContext $c, string $after, int $limit ): array {
		$site   = $this->site( $c );
		$groups = array();
		foreach ( $site->quiz_groups( $c->options ) as $group ) {
			if ( $group->home > self::after_id( $after ) ) {
				$groups[ $group->home ] = $group;
				if ( count( $groups ) >= min( $limit, 50 ) ) {
					break;
				}
			}
		}
		$posts = array();
		foreach ( $groups as $group ) {
			$posts = array_merge( $posts, $group->ids() );
		}
		$pro_ids  = LdSite::quiz_pro_ids( $posts );
		$settings = LdSite::settings( $posts, LdSite::QUIZ );
		$lists    = RawReader::post_meta( $posts, array( 'ld_quiz_questions' ) );
		$masters  = array();
		if ( '' !== $site->pro( 'master' ) && array() !== $pro_ids ) {
			foreach ( RawReader::rows_in( $site->pro( 'master' ), 'id', array_values( $pro_ids ), 'id' ) as $row ) {
				$masters[ (int) $row['id'] ] = $row;
			}
		}
		$qposts = array();
		foreach ( $lists as $meta ) {
			foreach ( array_keys( is_array( $meta['ld_quiz_questions'] ?? null ) ? $meta['ld_quiz_questions'] : array() ) as $qpost ) {
				$qposts[] = (int) $qpost;
			}
		}
		$qpro = array();
		foreach ( RawReader::post_meta( $qposts, array( 'question_pro_id' ) ) as $qpost => $meta ) {
			$qpro[ (int) $qpost ] = RawReader::int( $meta['question_pro_id'] ?? 0 );
		}
		$lists_by = array();
		$wanted   = array();
		$legacy   = array();
		foreach ( $posts as $post ) {
			$list = $lists[ $post ]['ld_quiz_questions'] ?? null;
			$ids  = array();
			if ( is_array( $list ) && array() !== $list ) {
				foreach ( $list as $qpost => $pro ) {
					$id = ( $qpro[ (int) $qpost ] ?? 0 ) > 0 ? $qpro[ (int) $qpost ] : RawReader::int( $pro );
					if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
						$ids[] = $id;
					}
				}
			} elseif ( isset( $pro_ids[ $post ] ) ) {
				$legacy[ $post ] = $pro_ids[ $post ];
			}
			$lists_by[ $post ] = $ids;
			$wanted            = array_merge( $wanted, $ids );
		}
		$rows = array();
		if ( '' !== $site->pro( 'question' ) ) {
			foreach ( RawReader::rows_in( $site->pro( 'question' ), 'id', $wanted, 'id' ) as $row ) {
				$rows[ (int) $row['id'] ] = $row;
			}
			if ( array() !== $legacy ) {
				global $wpdb;
				$by_quiz = array();
				foreach ( Db::rows( SqlPart::of( 'SELECT * FROM %i WHERE online = 1', LdSite::full( $site->pro( 'question' ) ) )->add( SqlPart::and_in( 'quiz_id', array_values( $legacy ) ) )->add( ' ORDER BY quiz_id, sort, id' ) ) as $row ) {
					$rows[ (int) $row['id'] ]           = $row;
					$by_quiz[ (int) $row['quiz_id'] ][] = (int) $row['id'];
				}
				foreach ( $legacy as $post => $pro ) {
					$lists_by[ $post ] = $by_quiz[ $pro ] ?? array();
				}
			}
		}
		$out = array();
		foreach ( $groups as $home => $group ) {
			$master    = $masters[ $pro_ids[ $home ] ?? 0 ] ?? array();
			$questions = array();
			foreach ( $group->members as $lang => $post ) {
				$questions[ $lang ] = array();
				foreach ( $lists_by[ $post ] ?? array() as $pro ) {
					if ( isset( $rows[ $pro ] ) ) {
						$questions[ $lang ][] = $rows[ $pro ];
					}
				}
			}
			$out[ $home ] = array(
				'members'   => $group->members,
				'home_lang' => $group->home_lang(),
				'settings'  => $settings[ $home ] ?? array(),
				'master'    => array_intersect_key( $master, array_flip( array( 'id', 'time_limit', 'quiz_run_once', 'quiz_run_once_type', 'question_random', 'answer_random', 'quiz_modus', 'questions_per_page', 'show_max_question', 'show_max_question_value', 'prerequisite', 'toplist_activated', 'form_activated' ) ) ),
				'questions' => $questions,
				'missing'   => count( $lists_by[ $home ] ?? array() ) - count( $questions[ $group->home_lang() ] ?? array() ),
			);
		}
		return $out;
	}

	public static function quiz_settings( array $s, array $master, bool $survey = false ): QuizSettings {
		$pass = $s['passingpercentage'] ?? ( $s['passing_percentage'] ?? '' );
		$pass = is_numeric( $pass ) && (float) $pass > 0 ? max( 0, min( 100, (int) round( (float) $pass ) ) ) : null;
		$max  = null;
		if ( '1' === (string) ( $master['quiz_run_once'] ?? '' ) && in_array( (string) ( $master['quiz_run_once_type'] ?? '' ), array( '1', '2' ), true ) ) {
			$max = 1;
		} elseif ( ( ! isset( $s['retry_restrictions'] ) || LdSite::on( $s['retry_restrictions'] ) ) && isset( $s['repeats'] ) && '' !== RawReader::str( $s['repeats'] ) ) {
			$max = min( 65535, RawReader::int( $s['repeats'] ) + 1 );
		}
		$limit  = RawReader::int( $master['time_limit'] ?? 0 );
		$paged  = ( isset( $master['quiz_modus'] ) && 3 !== (int) $master['quiz_modus'] ) || RawReader::int( $master['questions_per_page'] ?? 0 ) > 0;
		$policy = $paged ? new PolicyValues( delivery: Delivery::SEQUENTIAL, allow_back: true ) : new PolicyValues();
		return new QuizSettings(
			$survey ? null : $pass,
			$max,
			$limit > 0 ? min( QuizService::MAX_TIME_LIMIT, $limit ) : null,
			'1' === (string) ( $master['question_random'] ?? '' ),
			'1' === (string) ( $master['answer_random'] ?? '' ),
			ReviewMode::ANSWERS,
			1 !== $max,
			$survey ? QuizMode::SURVEY : QuizMode::GRADED,
			$policy
		);
	}

	protected function write( ImportContext $c, string $key, array $data, ?LedgerEntry $entry ): ?LmsWrite {
		self::tree_locks( true, true );
		$home       = (int) $key;
		$unit_entry = self::entry( $c, 'unit', $key );
		$unit       = null === $unit_entry ? null : ( Services::unit_repo()->get_many( array( $unit_entry->object_id ) )[ $unit_entry->object_id ] ?? null );
		if ( null === $unit ) {
			$this->finding( $c, 'quiz_not_imported', ImportObject::POST, $home );
			return null;
		}
		$unit_id = (int) $unit->id;
		$lang    = (string) $data['home_lang'];
		$base    = (array) ( $data['questions'][ $lang ] ?? array() );
		$master  = (array) $data['master'];
		$s       = (array) $data['settings'];
		if ( (int) $data['missing'] > 0 ) {
			$this->finding( $c, 'question_missing', ImportObject::UNIT, $unit_id, array( 'count' => (int) $data['missing'] ) );
		}
		$count  = count( $base );
		$draw   = ! empty( $master['show_max_question'] ) ? RawReader::int( $master['show_max_question_value'] ?? 0 ) : 0;
		$banked = $draw > 0 && $draw < $count;
		$survey = $count > 0 && array() === array_filter( $base, static fn( array $r ): bool => 'assessment_answer' !== strtolower( (string) $r['answer_type'] ) );
		$blocks = array();
		$notes  = array();
		$cats   = array();
		foreach ( (array) $data['members'] as $member_lang => $post ) {
			$own = (array) ( $data['questions'][ $member_lang ] ?? array() );
			if ( $member_lang !== $lang && count( $own ) !== $count ) {
				$this->finding( $c, 'translation_questions_differ', ImportObject::POST, (int) $post );
				$own = $base;
			}
			$blocks[ $post ] = array();
			foreach ( $base as $i => $row ) {
				$found = array();
				$attrs = LdQuestions::attrs( $home, $row, $own[ $i ] ?? $row, $found );
				if ( null === $attrs ) {
					if ( (int) $post === $home ) {
						$this->finding( $c, 'question_unreadable', ImportObject::QUESTION, (int) $row['id'], array( 'type' => sanitize_key( (string) $row['answer_type'] ) ) );
					}
					continue;
				}
				if ( $survey && 'single' === $attrs['qtype'] ) {
					$attrs['qtype'] = 'rating';
					$attrs['scale'] = array(
						'min' => 1,
						'max' => max( 2, min( 10, count( (array) ( $attrs['options'] ?? array() ) ) ) ),
					);
					unset( $attrs['options'] );
					$found = array_diff( $found, array( 'assessment_as_single' ) );
				}
				$cat = (int) ( self::entry( $c, 'tag', 'qpro:' . (int) ( $row['category_id'] ?? 0 ) )->object_id ?? 0 );
				if ( $cat > 0 ) {
					$attrs['category'] = $cat;
				}
				if ( (int) $post === $home ) {
					foreach ( $found as $note ) {
						$notes[ $note ] = ( $notes[ $note ] ?? 0 ) + 1;
					}
					$cats[ (int) $row['id'] ] = $attrs['uuid'];
				}
				$blocks[ $post ][] = LdQuestions::block( $attrs );
			}
		}
		foreach ( $notes as $note => $n ) {
			$this->finding( $c, $note, ImportObject::UNIT, $unit_id, array( 'count' => $n ) );
		}
		$host = $unit_id;
		if ( $banked ) {
			$host = $this->bank( $c, $key, (string) get_post_field( 'post_title', $home, 'raw' ), $blocks[ $home ] ?? array() );
		}
		$this->content( $c, (array) $data['members'], $banked ? array() : $blocks );
		Services::question_parser()->forget();
		$sync = Services::quiz_sync()->sync_post( $home, $c->actor );
		foreach ( $sync['problems'] as $problem ) {
			$this->finding(
				$c,
				'question_problem',
				ImportObject::UNIT,
				$unit_id,
				array(
					'code'  => $problem->code,
					'index' => $problem->index,
				)
			);
		}
		try {
			Services::quizzes()->update_settings( $unit_id, self::quiz_settings( $s, $master, $survey ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'quiz_settings_invalid', ImportObject::UNIT, $unit_id, array( 'code' => $e->error->value ) );
		}
		if ( $banked && $host > 0 ) {
			try {
				Services::banks()->set_draws(
					$unit_id,
					array(
						array(
							'bank_unit_id' => $host,
							'category_id'  => null,
							'count'        => $draw,
						),
					),
					$c->actor
				);
				self::put( $c, 'draw', $key, ImportObject::DRAW, $unit_id );
			} catch ( DomainError $e ) {
				$this->finding( $c, 'draw_refused', ImportObject::UNIT, $unit_id, array( 'code' => $e->error->value ) );
			}
		}
		foreach ( Services::quiz_repo()->questions( $host, false ) as $q ) {
			$pro = array_search( (string) $q['uuid'], $cats, true );
			if ( false !== $pro ) {
				self::put( $c, 'q', $key . ':' . $pro, ImportObject::QUESTION, (int) $q['id'] );
			}
		}
		$this->extras( $c, $unit_id, $s, $master );
		return new LmsWrite( ImportObject::UNIT, $unit_id );
	}

	private function content( ImportContext $c, array $members, array $blocks ): void {
		global $wpdb;
		foreach ( $members as $post ) {
			$post    = (int) $post;
			$entry   = self::entry( $c, 'qcontent', (string) $post );
			$current = (string) Db::value( 'SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $post );
			$orig    = null !== $entry && is_array( $entry->prev ) && is_string( $entry->prev['post_content'] ?? null ) ? $entry->prev['post_content'] : $current;
			if ( null === $entry ) {
				self::put( $c, 'qcontent', (string) $post, ImportObject::POST, $post, 'content', LedgerMode::ADOPTED, array( 'post_content' => $current ) );
			}
			$list = $blocks[ $post ] ?? array();
			$new  = array() === $list ? LdQuestions::strip( $orig ) : ( '' !== trim( LdQuestions::strip( $orig ) ) ? rtrim( LdQuestions::strip( $orig ) ) . "\n\n" : '' ) . implode( "\n\n", $list );
			if ( $new !== $current ) {
				Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $new, $post );
				clean_post_cache( $post );
			}
		}
	}

	private function bank( ImportContext $c, string $key, string $title, array $blocks ): int {
		$entry   = self::entry( $c, 'bank', $key );
		$post_id = (int) ( $entry->prev['post_id'] ?? 0 );
		$content = implode( "\n\n", $blocks );
		/* translators: %s: the quiz's title. */
		$name = sprintf( __( '%s (question bank)', 'rooster-lms' ), $title );
		if ( $post_id > 0 && false !== get_post_status( $post_id ) ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_title'   => $name,
						'post_content' => $content,
					)
				)
			);
			$unit = Services::courses()->ensure_unit_for_post( $post_id );
		} else {
			$post_id = (int) wp_insert_post(
				wp_slash(
					array(
						'post_type'    => PostTypes::QUIZ,
						'post_status'  => 'publish',
						'post_title'   => $name,
						'post_content' => $content,
					)
				)
			);
			if ( $post_id <= 0 ) {
				return 0;
			}
			$unit = Services::courses()->ensure_unit_for_post( $post_id );
			Services::courses()->sync_post_state( $post_id );
			self::put( $c, 'bank', $key, ImportObject::BANK, $unit, '', LedgerMode::COPIED, array( 'post_id' => $post_id ) );
		}
		if ( $unit <= 0 ) {
			return 0;
		}
		try {
			Services::quizzes()->update_settings( $unit, new QuizSettings( mode: QuizMode::BANK ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'bank_settings', ImportObject::BANK, $unit, array( 'code' => $e->error->value ) );
		}
		Services::question_parser()->forget();
		Services::quiz_sync()->sync_post( $post_id, $c->actor );
		return $unit;
	}

	private function extras( ImportContext $c, int $unit, array $s, array $master ): void {
		if ( RawReader::int( $s['certificate'] ?? 0 ) > 0 ) {
			$this->finding( $c, 'quiz_certificate', ImportObject::UNIT, $unit );
		}
		if ( ! empty( $master['prerequisite'] ) ) {
			$this->finding( $c, 'quiz_prerequisite', ImportObject::UNIT, $unit );
		}
		if ( ! empty( $master['toplist_activated'] ) ) {
			$this->finding( $c, 'quiz_leaderboard', ImportObject::UNIT, $unit );
		}
		if ( ! empty( $master['form_activated'] ) ) {
			$this->finding( $c, 'quiz_custom_form', ImportObject::UNIT, $unit );
		}
		if ( LdSite::on( $s['quiz_materials_enabled'] ?? '' ) && '' !== RawReader::str( $s['quiz_materials'] ?? '' ) ) {
			$this->finding( $c, 'quiz_materials', ImportObject::UNIT, $unit );
		}
	}

	protected function alive( ImportContext $c, LedgerEntry $entry ): bool {
		return array() !== Services::quiz_repo()->questions( $entry->object_id, false ) || array() !== Services::banks()->draws( $entry->object_id );
	}

	protected function undo_phases( ImportContext $c ): array {
		$forget = static fn( array $entries ): array => array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries );
		return array(
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::DRAW,
				'draw',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					Db::query( SqlPart::of( 'DELETE FROM %i WHERE 1 = 1', Db::table( 'question_draws' ) )->add( SqlPart::and_in( 'quiz_unit_id', $ids ) ) );
					Services::banks()->forget();
					return $ids;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::BANK,
				'bank',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					MsQuizzes::delete_quizzes( $ids );
					foreach ( $entries as $e ) {
						$post = (int) ( $e->prev['post_id'] ?? 0 );
						if ( $post > 0 && PostTypes::QUIZ === get_post_type( $post ) ) {
							wp_delete_post( $post, true );
						}
					}
					return $ids;
				}
			),
			fn( array $cur, float $deadline ): ?array => $this->walk( $c, ImportObject::QUESTION, 'q', $cur, $deadline, $forget, 500 ),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::UNIT,
				'quiz',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					$ids = RawReader::ids( array_map( static fn( LedgerEntry $e ): int => $e->object_id, $entries ) );
					MsQuizzes::delete_quizzes( $ids );
					return $ids;
				},
				50
			),
			fn( array $cur, float $deadline ): ?array => $this->walk(
				$c,
				ImportObject::POST,
				'qcontent',
				$cur,
				$deadline,
				static function ( array $entries ): array {
					global $wpdb;
					$done = array();
					foreach ( $entries as $e ) {
						if ( is_array( $e->prev ) && is_string( $e->prev['post_content'] ?? null ) ) {
							Transaction::run( static fn() => Db::query( 'UPDATE %i SET post_content = %s WHERE ID = %d', $wpdb->posts, $e->prev['post_content'], $e->object_id ) );
							clean_post_cache( $e->object_id );
						}
						$done[] = $e->object_id;
					}
					return $done;
				}
			),
		);
	}
}
