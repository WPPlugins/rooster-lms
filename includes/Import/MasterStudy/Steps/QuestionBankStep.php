<?php

namespace RoosterLMS\Import\MasterStudy\Steps;

use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Assessment\QuizSettings;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\Services;
use RoosterLMS\Import\ImportContext;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\LedgerMode;
use RoosterLMS\Import\MasterStudy\Group;
use RoosterLMS\Import\MasterStudy\QuestionMapper;
use RoosterLMS\Import\MasterStudy\Reader;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\StepCount;

defined( 'ABSPATH' ) || exit;

final class QuestionBankStep extends BaseStep {

	public const TAXONOMY = 'stm_lms_question_taxonomy';

	public const ORPHANS = 'orphans';

	public function key(): string {
		return 'question_bank';
	}

	private function model(): array {
		global $wpdb;
		$categories = array();
		$sql        = 'SELECT t.term_id, t.name, t.slug FROM %i t JOIN %i tt ON tt.term_id = t.term_id AND tt.taxonomy = %s';
		$args       = array( $wpdb->terms, $wpdb->term_taxonomy, self::TAXONOMY );
		if ( $this->site->has_icl() ) {
			$sql   .= ' LEFT JOIN %i icl ON icl.element_id = tt.term_taxonomy_id AND icl.element_type = %s WHERE icl.source_language_code IS NULL';
			$args[] = Schema::table( Schema::ICL );
			$args[] = 'tax_' . self::TAXONOMY;
		}
		foreach ( Db::rows( $sql . ' ORDER BY t.term_id', $args ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the query is built above from constant SQL and placeholders only; every value is a replacement.
			$categories[ (int) $row['term_id'] ] = array(
				'name' => trim( wp_strip_all_tags( html_entity_decode( (string) $row['name'], ENT_QUOTES, 'UTF-8' ) ) ),
				'slug' => (string) $row['slug'],
			);
		}
		$groups = array();
		$index  = array();
		foreach ( $this->site->questions() as $group ) {
			$groups[ $group->home ] = $group;
			foreach ( $group->members as $post_id ) {
				$index[ $post_id ] = $group->home;
			}
		}
		$homes   = array_keys( $groups );
		$types   = array();
		$status  = array();
		$terms   = array();
		$used    = array();
		$draws   = array();
		$banks   = array();
		$quizzes = $this->site->quizzes();
		if ( array() !== $homes ) {
			foreach ( array_chunk( $homes, Reader::CHUNK ) as $chunk ) {
				foreach ( Db::rows( 'SELECT ID, post_status FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $wpdb->posts ), $chunk ) ) as $row ) {
					$status[ (int) $row['ID'] ] = (string) $row['post_status'];
				}
				foreach ( Db::rows( 'SELECT tr.object_id, tt.term_id FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY tr.object_id, tt.term_id', array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, self::TAXONOMY ), $chunk ) ) as $row ) {
					if ( isset( $categories[ (int) $row['term_id'] ] ) ) {
						$terms[ (int) $row['object_id'] ][] = (int) $row['term_id'];
					}
				}
			}
			foreach ( Reader::post_meta( $homes, array( Schema::QUESTION_TYPE, Schema::QUESTION_ANSWERS ) ) as $id => $m ) {
				$types[ $id ] = strtolower( trim( Reader::str( $m[ Schema::QUESTION_TYPE ] ?? '' ) ) );
				if ( 'question_bank' === $types[ $id ] ) {
					$answers                   = QuestionMapper::answers( is_array( $m[ Schema::QUESTION_ANSWERS ] ?? null ) ? $m[ Schema::QUESTION_ANSWERS ] : array() );
					$types[ $id . ':answers' ] = $answers;
				}
			}
		}
		$quiz_ids = array();
		foreach ( $quizzes as $quiz ) {
			$quiz_ids = array_merge( $quiz_ids, $quiz->ids() );
		}
		$lists = Reader::post_meta( $quiz_ids, array( Schema::QUIZ_QUESTIONS ) );
		$slugs = array();
		foreach ( $categories as $term => $c ) {
			$slugs[ $c['slug'] ] = $term;
		}
		foreach ( $quizzes as $quiz ) {
			foreach ( $quiz->ids() as $post_id ) {
				foreach ( QuizzesStep::question_list( $lists[ $post_id ][ Schema::QUIZ_QUESTIONS ] ?? '' ) as $qpost ) {
					$home          = $index[ $qpost ] ?? $qpost;
					$used[ $home ] = true;
					if ( $post_id !== $quiz->home || 'question_bank' !== ( $types[ $home ] ?? '' ) ) {
						continue;
					}
					$answer = ( $types[ $home . ':answers' ] ?? array() )[0] ?? array();
					$wanted = array();
					foreach ( (array) ( $answer['categories'] ?? array() ) as $cat ) {
						$slug = is_array( $cat ) ? (string) ( $cat['slug'] ?? '' ) : '';
						if ( isset( $slugs[ $slug ] ) ) {
							$wanted[] = $slugs[ $slug ];
						}
					}
					$number = Reader::int( $answer['number'] ?? 0 );
					if ( array() !== $wanted && $number > 0 ) {
						$draws[ $quiz->home ][] = array(
							'terms'  => array_values( array_unique( $wanted ) ),
							'number' => $number,
						);
					}
				}
			}
		}
		$translations = 0;
		foreach ( $homes as $home ) {
			if ( 'publish' !== ( $status[ $home ] ?? '' ) || 'question_bank' === ( $types[ $home ] ?? '' ) ) {
				continue;
			}
			$in_bank = false;
			foreach ( $terms[ $home ] ?? array() as $term ) {
				$key = 'cat:' . $term;
				if ( ! isset( $banks[ $key ] ) ) {
					$banks[ $key ] = array(
						/* translators: %s: name of a question category. */
						'name'  => sprintf( __( 'Question bank: %s', 'rooster-lms' ), $categories[ $term ]['name'] ),
						'term'  => $term,
						'homes' => array(),
					);
				}
				$banks[ $key ]['homes'][] = $home;
				$in_bank                  = true;
			}
			if ( ! $in_bank && ! isset( $used[ $home ] ) ) {
				$banks[ self::ORPHANS ]          ??= array(
					'name'  => __( 'Imported questions', 'rooster-lms' ),
					'term'  => 0,
					'homes' => array(),
				);
				$banks[ self::ORPHANS ]['homes'][] = $home;
				$in_bank                           = true;
			}
			if ( $in_bank ) {
				$translations += count( $groups[ $home ]->members ) - 1;
			}
		}
		return array(
			'categories'   => $categories,
			'banks'        => $banks,
			'draws'        => $draws,
			'groups'       => $groups,
			'translations' => $translations,
		);
	}

	public function count( ImportContext $c ): StepCount {
		unset( $c );
		$m         = $this->model();
		$questions = 0;
		$refused   = 0;
		foreach ( $m['banks'] as $bank ) {
			$questions += count( $bank['homes'] );
			$blocks     = $this->blocks( $bank, 0, $m['groups'] );
			$refused   += count( $blocks['missing'] ) + count( $blocks['unsupported'] ) + count( $blocks['problems'] );
		}
		return new StepCount(
			count( $m['categories'] ) + count( $m['banks'] ) + count( $m['draws'] ),
			array(
				'categories'             => count( $m['categories'] ),
				'banks'                  => count( $m['banks'] ),
				'bank_questions'         => $questions,
				'bank_questions_refused' => $refused,
				'orphans'                => count( $m['banks'][ self::ORPHANS ]['homes'] ?? array() ),
				'quizzes_drawing'        => count( $m['draws'] ),
			)
		);
	}

	public function batch( ImportContext $c, string $after, int $limit, float $deadline ): ?string {
		unset( $after, $limit, $deadline );
		if ( $c->dry_run ) {
			return null;
		}
		$m   = $this->model();
		$sum = array();
		$ids = array();
		foreach ( $m['categories'] as $term => $category ) {
			list( $ids[ $term ], $outcome )  = $this->category( $c, $term, $category );
			$sum[ 'categories_' . $outcome ] = ( $sum[ 'categories_' . $outcome ] ?? 0 ) + 1;
		}
		$units = array();
		$sizes = array();
		foreach ( $m['banks'] as $key => $bank ) {
			list( $units[ $key ], $outcome, $sizes[ $key ], $counts ) = $this->bank( $c, $key, $bank, $bank['term'] > 0 ? ( $ids[ $bank['term'] ] ?? 0 ) : 0, $m['groups'] );
			$sum[ 'banks_' . $outcome ]                               = ( $sum[ 'banks_' . $outcome ] ?? 0 ) + 1;
			foreach ( $counts as $counter => $n ) {
				$sum[ $counter ] = ( $sum[ $counter ] ?? 0 ) + $n;
			}
		}
		foreach ( $m['draws'] as $quiz_home => $entries ) {
			$outcome                    = $this->draws( $c, (int) $quiz_home, $entries, $units, $sizes );
			$sum[ 'draws_' . $outcome ] = ( $sum[ 'draws_' . $outcome ] ?? 0 ) + 1;
		}
		if ( $m['translations'] > 0 ) {
			$this->finding( $c, 'bank_translations', ImportObject::BANK, 0, array( 'count' => $m['translations'] ) );
		}
		$this->totals( $c, $sum );
		return null;
	}

	private function category( ImportContext $c, int $term, array $category ): array {
		$key   = (string) $term;
		$check = self::checksum( $category );
		$entry = $this->entry( 'question_category', $key );
		$cats  = Services::question_categories();
		$have  = null !== $entry ? $cats->get( $entry->object_id ) : null;
		if ( null !== $have && $entry->checksum === $check ) {
			return array( (int) $have['id'], 'unchanged' );
		}
		$mode = $entry->mode ?? LedgerMode::COPIED;
		if ( null === $have ) {
			$found = $cats->by_slug( sanitize_title( $category['slug'] ) );
			if ( null !== $found ) {
				$have = $found;
				$mode = LedgerMode::ADOPTED;
			} else {
				$have = $cats->create( '' !== $category['name'] ? $category['name'] : $category['slug'], $c->actor, $category['slug'] );
				$mode = LedgerMode::COPIED;
			}
		} elseif ( LedgerMode::COPIED === $mode && '' !== $category['name'] && $have['name'] !== $category['name'] ) {
			$have = $cats->rename( (int) $have['id'], $category['name'], $c->actor );
		}
		$id = (int) $have['id'];
		Transaction::run(
			static function () use ( $c, $key, $id, $check, $mode ): void {
				$c->ledger->put( 'question_category', $key, ImportObject::QUESTION_CATEGORY, $id, $check, $mode, null, $c->run->id );
			}
		);
		return array( $id, null === $entry ? 'created' : 'updated' );
	}

	private function blocks( array $bank, int $category, array $groups ): array {
		$ids = array();
		foreach ( $bank['homes'] as $home ) {
			$ids = array_merge( $ids, isset( $groups[ $home ] ) ? $groups[ $home ]->ids() : array( $home ) );
		}
		$data   = QuizzesStep::question_data( $ids );
		$out    = array(
			'content'     => '',
			'valid'       => 0,
			'missing'     => array(),
			'unsupported' => array(),
			'problems'    => array(),
		);
		$blocks = array();
		$placed = array();
		foreach ( $bank['homes'] as $home ) {
			$base = $data[ $home ] ?? null;
			if ( null === $base ) {
				$out['missing'][] = $home;
				continue;
			}
			$all = array();
			foreach ( isset( $groups[ $home ] ) ? $groups[ $home ]->ids() : array( $home ) as $member ) {
				if ( isset( $data[ $member ] ) && strtolower( $data[ $member ]['type'] ) === strtolower( $base['type'] ) ) {
					$all[] = $data[ $member ]['answers'];
				}
			}
			$attrs = QuestionMapper::attrs( $home, $base, $base, $all );
			if ( null === $attrs ) {
				$out['unsupported'][ $home ] = sanitize_key( $base['type'] );
				continue;
			}
			if ( $category > 0 ) {
				$attrs['category'] = $category;
			}
			$blocks[] = QuestionMapper::block( $attrs );
			$placed[] = array( $home, count( (array) ( $attrs['options'] ?? array() ) ) );
		}
		$out['content'] = implode( "\n\n", $blocks );
		$out['valid']   = count( $blocks );
		foreach ( Services::question_parser()->parse( $out['content'] )['problems'] as $problem ) {
			$at = $placed[ $problem->index ] ?? null;
			if ( null !== $at ) {
				$out['problems'][ $at[0] ] = array(
					'code'    => $problem->code,
					'options' => $at[1],
				);
				--$out['valid'];
			}
		}
		return $out;
	}

	private function bank( ImportContext $c, string $key, array $bank, int $category, array $groups ): array {
		$set     = $this->blocks( $bank, $category, $groups );
		$content = $set['content'];
		$valid   = $set['valid'];
		$check   = self::checksum( array( $bank['name'], $category, sha1( $content ) ) );
		$entry   = $this->entry( 'question_bank', $key );
		$post_id = (int) ( $entry->prev['post_id'] ?? 0 );
		$unit_id = null !== $entry ? $entry->object_id : 0;
		$exists  = $unit_id > 0 && array() !== Services::unit_repo()->get_many( array( $unit_id ) ) && 'trash' !== get_post_status( $post_id ) && false !== get_post_status( $post_id );
		if ( $exists && $entry->checksum === $check ) {
			return array( $unit_id, 'unchanged', $valid, array() );
		}
		$refused = count( $set['missing'] ) + count( $set['unsupported'] ) + count( $set['problems'] );
		foreach ( $set['missing'] as $home ) {
			$this->finding( $c, 'bank_question_missing', ImportObject::POST, $home, array( 'bank' => $key ) );
		}
		foreach ( $set['unsupported'] as $home => $type ) {
			$this->finding( $c, 'question_unsupported', ImportObject::QUESTION, $home, array( 'type' => $type ) );
		}
		foreach ( $set['problems'] as $home => $problem ) {
			$this->finding(
				$c,
				'bank_question_problem',
				ImportObject::QUESTION,
				$home,
				array(
					'code'    => $problem['code'],
					'options' => $problem['options'],
					'bank'    => $key,
				)
			);
		}
		$counts = array_filter(
			array(
				'bank_questions_created' => $valid,
				'bank_questions_refused' => $refused,
			)
		);
		if ( $exists ) {
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_title'   => $bank['name'],
					'post_content' => wp_slash( $content ),
				)
			);
		} else {
			$post_id = (int) wp_insert_post(
				array(
					'post_type'    => PostTypes::QUIZ,
					'post_status'  => 'publish',
					'post_title'   => $bank['name'],
					'post_content' => wp_slash( $content ),
				)
			);
			if ( $post_id <= 0 ) {
				$this->finding( $c, 'bank_not_created', ImportObject::BANK, (int) $bank['term'] );
				return array( 0, 'skipped', 0, array( 'bank_questions_refused' => count( $bank['homes'] ) ) );
			}
			$unit_id = Services::courses()->ensure_unit_for_post( $post_id );
			Services::courses()->sync_post_state( $post_id );
		}
		if ( $unit_id <= 0 ) {
			$this->finding( $c, 'bank_not_created', ImportObject::BANK, (int) $bank['term'] );
			wp_delete_post( $post_id, true );
			return array( 0, 'skipped', 0, array( 'bank_questions_refused' => count( $bank['homes'] ) ) );
		}
		try {
			Services::quizzes()->update_settings( $unit_id, new QuizSettings( mode: QuizMode::BANK ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'bank_settings', ImportObject::BANK, $unit_id, array( 'code' => $e->error->value ) );
		}
		Services::quiz_sync()->sync_post( $post_id, $c->actor );
		Transaction::run(
			static function () use ( $c, $key, $unit_id, $check, $post_id ): void {
				$c->ledger->put( 'question_bank', $key, ImportObject::BANK, $unit_id, $check, LedgerMode::COPIED, array( 'post_id' => $post_id ), $c->run->id );
			}
		);
		return array( $unit_id, null === $entry ? 'created' : 'updated', $valid, $counts );
	}

	private function draws( ImportContext $c, int $home, array $entries, array $units, array $sizes ): string {
		$quiz = $this->entry( 'quiz', (string) $home );
		if ( null === $quiz || array() === Services::unit_repo()->get_many( array( $quiz->object_id ) ) ) {
			$this->finding( $c, 'bank_quiz_missing', ImportObject::POST, $home );
			return 'skipped';
		}
		$draws = array();
		foreach ( $entries as $entry ) {
			$total = 0;
			foreach ( $entry['terms'] as $term ) {
				$total += $sizes[ 'cat:' . $term ] ?? 0;
			}
			if ( $total <= 0 ) {
				$this->finding( $c, 'bank_empty', ImportObject::POST, $home );
				continue;
			}
			$left  = min( $entry['number'], $total );
			$terms = array_values( array_filter( $entry['terms'], static fn( int $t ): bool => ( $sizes[ 'cat:' . $t ] ?? 0 ) > 0 ) );
			if ( count( $terms ) > 1 ) {
				$this->finding( $c, 'bank_draw_split', ImportObject::POST, $home, array( 'categories' => count( $terms ) ) );
			}
			foreach ( $terms as $i => $term ) {
				$size  = $sizes[ 'cat:' . $term ];
				$count = count( $terms ) - 1 === $i ? $left : min( $left, (int) round( $entry['number'] * $size / $total ) );
				$left -= $count;
				$cat   = $this->entry( 'question_category', (string) $term );
				if ( $count > 0 && ( $units[ 'cat:' . $term ] ?? 0 ) > 0 ) {
					$draws[] = array(
						'bank_unit_id' => $units[ 'cat:' . $term ],
						'category_id'  => null === $cat ? 0 : $cat->object_id,
						'count'        => min( $count, \RoosterLMS\Assessment\Banks::MAX_COUNT ),
					);
				}
			}
		}
		$check = self::checksum( $draws );
		$old   = $this->entry( 'question_draw', (string) $home );
		if ( null !== $old && $old->checksum === $check ) {
			return 'unchanged';
		}
		try {
			Services::banks()->set_draws( $quiz->object_id, array_slice( $draws, 0, \RoosterLMS\Assessment\Banks::MAX_DRAWS ), $c->actor );
		} catch ( DomainError $e ) {
			$this->finding( $c, 'bank_draws_invalid', ImportObject::UNIT, $quiz->object_id, array( 'code' => $e->error->value ) );
			return 'skipped';
		}
		Transaction::run(
			static function () use ( $c, $home, $quiz, $check ): void {
				$c->ledger->put( 'question_draw', (string) $home, ImportObject::DRAW, $quiz->object_id, $check, LedgerMode::COPIED, null, $c->run->id );
			}
		);
		return null === $old ? 'created' : 'updated';
	}

	public function undo( ImportContext $c, array $cursor, float $deadline ): ?array {
		return self::phases(
			$cursor,
			array(
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::DRAW,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids = array_map( static fn( $e ): int => $e->object_id, $entries );
						Db::query( 'DELETE FROM %i WHERE quiz_unit_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_draws' ) ), $ids ) );
						Services::banks()->forget();
						return $ids;
					}
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::BANK,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$ids   = array();
						$posts = array();
						foreach ( $entries as $entry ) {
							$ids[]   = $entry->object_id;
							$posts[] = (int) ( $entry->prev['post_id'] ?? 0 );
						}
						Services::banks()->forget_units( $ids );
						QuizzesStep::delete_quizzes( $ids );
						foreach ( array_filter( $posts ) as $post_id ) {
							wp_delete_post( $post_id, true );
						}
						return $ids;
					},
					10
				),
				fn( array $cur ): ?array => $this->walk(
					$c,
					ImportObject::QUESTION_CATEGORY,
					$cur,
					$deadline,
					static function ( array $entries ): array {
						$copied = array();
						foreach ( $entries as $entry ) {
							if ( LedgerMode::COPIED === $entry->mode ) {
								$copied[] = $entry->object_id;
							}
						}
						if ( array() !== $copied ) {
							Db::query( 'UPDATE %i SET category_id = NULL WHERE category_id IN (' . implode( ',', array_fill( 0, count( $copied ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ) ), $copied ) );
							Db::query( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $copied ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_categories' ) ), $copied ) );
						}
						Services::question_categories()->forget();
						return array_map( static fn( $e ): int => $e->object_id, $entries );
					}
				),
			)
		);
	}
}
