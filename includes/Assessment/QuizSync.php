<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Services;
use RoosterLMS\Ledger\Event;
use RoosterLMS\Ledger\EventSource;
use RoosterLMS\Ledger\EventWriter;
use RoosterLMS\Ledger\Verb;

defined( 'ABSPATH' ) || exit;

final class QuizSync {

	public const REMOVED = 2;

	private static bool $registered = false;

	private array $last = array();

	private static array $new_epochs = array();

	public static function expect_new_epoch( int $unit_id, string $uuid ): void {
		self::$new_epochs[ $unit_id ][ strtolower( $uuid ) ] = true;
	}

	public static function drop_new_epochs( int $unit_id ): void {
		unset( self::$new_epochs[ $unit_id ] );
	}

	public function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		add_action( 'save_post_' . PostTypes::QUIZ, array( $this, 'on_save' ), 20, 2 );
		add_action( 'rooster_lms_h5p_content_saved', array( $this, 'on_h5p_content_saved' ), 10, 2 );
		add_action( 'rooster_lms_questions_versioned', array( Realign::class, 'on_versioned' ), 10, 2 );
	}

	public function on_h5p_content_saved( int $content_id, Actor $actor ): array {
		$posts = array_map( 'intval', Db::col( "SELECT /* outside-tx */ DISTINCT u.home_post_id FROM %i q JOIN %i v ON v.id = q.version_id JOIN %i u ON u.id = q.unit_id WHERE q.state = 1 AND q.qtype = %d AND u.home_post_id > 0 AND JSON_VALID(v.answer_key) AND CAST(JSON_UNQUOTE(JSON_EXTRACT(v.answer_key, '$.h5p.content_id')) AS UNSIGNED) = %d", Db::table( 'questions' ), Db::table( 'question_versions' ), Db::table( 'units' ), QuestionType::H5P->value, $content_id ) );
		foreach ( $posts as $post_id ) {
			$this->sync_post( $post_id, $actor );
		}
		return $posts;
	}

	public function on_save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status ) {
			return;
		}
		$user  = get_current_user_id();
		$actor = $user > 0 ? new Actor( $user, EventSource::ADMIN ) : Actor::system();
		$this->sync_post( $post_id, $actor );
	}

	public function last_result( int $post_id ): ?array {
		return $this->last[ $post_id ] ?? null;
	}

	public function sync_post( int $post_id, Actor $actor ): array {
		$out = array(
			'status'           => 'unmapped',
			'questions'        => 0,
			'versions_created' => 0,
			'reworded'         => 0,
			'removed'          => 0,
			'versioned'        => array(),
			'problems'         => array(),
		);
		if ( PostTypes::QUIZ !== get_post_type( $post_id ) ) {
			return $out;
		}
		Services::unit_repo()->forget( array(), array( $post_id ) );
		$unit_id = Services::unit_repo()->id_for_post( $post_id );
		if ( $unit_id <= 0 ) {
			$this->last[ $post_id ] = $out;
			return $out;
		}
		$unit   = Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null;
		$survey = null !== $unit && QuizMode::SURVEY->value === $unit->quiz_mode;
		$parsed = Services::question_parser()->parse( (string) get_post_field( 'post_content', $post_id, 'raw' ), $survey );
		Services::question_parser()->forget( $post_id );
		$translations = $this->translation_posts( $unit_id, $post_id );
		$result       = Transaction::run(
			function () use ( $unit_id, $post_id, $parsed, $actor, $translations ): array {
				$unit = Db::row( 'SELECT id, home_post_id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $unit_id );
				if ( null === $unit ) {
					return array( 'status' => 'unmapped' );
				}
				if ( (int) $unit['home_post_id'] !== $post_id ) {
					return array( 'status' => 'translation' );
				}
				return $this->mirror( $unit_id, $parsed['blocks'], $parsed['problems'], $actor, $translations );
			}
		);
		Services::quiz_repo()->forget( $unit_id );
		Services::snapshots()->forget();
		$out['status']           = (string) $result['status'];
		$out['questions']        = (int) ( $result['questions'] ?? 0 );
		$out['versions_created'] = (int) ( $result['versions_created'] ?? 0 );
		$out['reworded']         = (int) ( $result['reworded'] ?? 0 );
		$out['removed']          = (int) ( $result['removed'] ?? 0 );
		$out['versioned']        = (array) ( $result['versioned'] ?? array() );
		$out['problems']         = 'synced' === $out['status'] || 'problems' === $out['status'] ? $parsed['problems'] : array();
		if ( 'synced' === $out['status'] && array() !== $parsed['problems'] ) {
			$out['status'] = 'problems';
		}
		$this->last[ $post_id ] = $out;
		return $out;
	}

	public static function same_version( string $hash, bool $has_snapshot, QuestionBlock $block ): bool {
		return $hash === $block->version_hash() || ( ! $has_snapshot && $hash === $block->key->hash( $block->points ) );
	}

	public static function changes_of( QuestionKey $key, float $points, string $hash, ?QuestionDisplay $display, QuestionBlock $block ): int {
		$new     = $block->display();
		$display = $display ?? $new;
		$bumped  = 0;
		if ( $block->revision > 0 && QuestionBlock::hash_of( $key, $points, $display, $block->revision ) !== $hash && QuestionBlock::hash_of( $key, $points, $display, $block->revision - 1 ) === $hash ) {
			$bumped = 1;
		}
		$mask = VersionChange::between( $key, $points, $display, $block->key, $block->points, $new, $bumped );
		return 0 === $mask && $hash !== $block->version_hash() ? VersionChange::FORCED->value : $mask;
	}

	private function mirror( int $unit_id, array $blocks, array $problems, Actor $actor, array $translations ): array {
		global $wpdb;
		$now      = Transaction::now();
		$existing = array();
		foreach ( Db::rows( 'SELECT id, uuid, position, qtype, version_id, state, time_limit_sec, is_required, category_id, difficulty, skill_id, expected_time_sec, family_id, origin_uuid FROM %i WHERE unit_id = %d ORDER BY id FOR UPDATE', Db::table( 'questions' ), $unit_id ) as $row ) {
			$existing[ (string) $row['uuid'] ] = $row;
		}
		$version_ids = array_values( array_filter( array_map( static fn( array $r ): int => (int) $r['version_id'], $existing ) ) );
		$versions    = array();
		$snaps       = array();
		if ( array() !== $version_ids ) {
			foreach ( Db::rows( 'SELECT id, version_no, points, answer_key, key_hash FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $version_ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'question_versions' ) ), $version_ids ) ) as $row ) {
				$versions[ (int) $row['id'] ] = $row;
			}
			foreach ( Db::rows( "SELECT version_id, display, display_hash, exact, frozen_at FROM %i WHERE lang = '' AND version_id IN (" . implode( ',', array_fill( 0, count( $version_ids ), '%d' ) ) . ') FOR UPDATE', array_merge( array( Db::table( 'question_snapshots' ) ), $version_ids ) ) as $row ) {
				$snaps[ (int) $row['version_id'] ] = $row;
			}
		}
		$events    = array();
		$created   = 0;
		$reworded  = 0;
		$keep      = array();
		$ids       = array();
		$freeze    = array();
		$versioned = array();
		$fresh = array();
		foreach ( $blocks as $block ) {
			if ( ! isset( $existing[ $block->uuid ] ) ) {
				$fresh[] = $block->uuid;
			}
		}
		$identities = Lineage::identities_for( $fresh );
		$families = self::heads_in( $blocks );
		$late     = array();
		$skilled  = array();
		$asked = self::$new_epochs[ $unit_id ] ?? array();
		unset( self::$new_epochs[ $unit_id ] );
		$copies = array();
		$media = array();
		foreach ( $blocks as $block ) {
			foreach ( array( (int) ( $block->meta['media'] ?? 0 ), (int) ( $block->meta['stimulus']['media'] ?? 0 ) ) as $attachment ) {
				if ( $attachment > 0 ) {
					$media[ $attachment ] = $attachment;
				}
			}
		}
		if ( array() !== $media ) {
			_prime_post_caches( array_values( $media ), false, false );
		}
		foreach ( $blocks as $position => $block ) {
			++$position;
			$keep[ $block->uuid ] = true;
			$row                  = $existing[ $block->uuid ] ?? null;
			$limit    = $block->time_limit;
			$required = empty( $block->meta['required'] ) ? 0 : 1;
			$category = $block->category_id;
			$family   = self::head_id( $families[ $block->uuid ] ?? '', $ids, $existing );
			if ( false === $family ) {
				$family = null === $row || null === $row['family_id'] ? null : (int) $row['family_id'];
				$late[] = $block->uuid;
			}
			$live = ( null === $limit ? SqlPart::of( 'time_limit_sec = NULL' ) : SqlPart::of( 'time_limit_sec = %d', $limit ) )
				->add( SqlPart::of( ', is_required = %d', $required ) )
				->add( null === $category ? SqlPart::of( ', category_id = NULL' ) : SqlPart::of( ', category_id = %d', $category ) )
				->add( SqlPart::of( ', difficulty = %d', $block->difficulty ) )
				->add( null === $block->skill_id ? SqlPart::of( ', skill_id = NULL' ) : SqlPart::of( ', skill_id = (SELECT s.id FROM %i s WHERE s.id = %d)', Db::table( 'skills' ), $block->skill_id ) )
				->add( null === $block->expected_time ? SqlPart::of( ', expected_time_sec = NULL' ) : SqlPart::of( ', expected_time_sec = %d', $block->expected_time ) )
				->add( null === $family ? SqlPart::of( ', family_id = NULL' ) : SqlPart::of( ', family_id = %d', $family ) );
			if ( null === $row ) {
				$identity = $identities[ $block->uuid ];
				Db::query(
					SqlPart::of( 'INSERT INTO %i SET uuid = %s, global_uuid = %s, origin_uuid = ', Db::table( 'questions' ), $block->uuid, $identity['global_uuid'] )
						->add( null === $identity['origin_uuid'] ? SqlPart::of( 'NULL' ) : SqlPart::of( '%s', $identity['origin_uuid'] ) )
						->add( SqlPart::of( ', unit_id = %d, position = %d, qtype = %d, state = %d, ', $unit_id, $position, $block->type->value, QuestionState::ACTIVE->value ) )
						->add( $live )
				);
				$question = Db::insert_id();
				$current  = 0;
				if ( null !== $block->skill_id || null !== $category ) {
					$skilled[] = $question;
				}
			} else {
				$question = (int) $row['id'];
				$current  = (int) $row['version_id'];
				$stored   = null === $row['time_limit_sec'] ? null : (int) $row['time_limit_sec'];
				$cat      = null === ( $row['category_id'] ?? null ) ? null : (int) $row['category_id'];
				$skill    = null === ( $row['skill_id'] ?? null ) ? null : (int) $row['skill_id'];
				$expected = null === ( $row['expected_time_sec'] ?? null ) ? null : (int) $row['expected_time_sec'];
				$fam      = null === ( $row['family_id'] ?? null ) ? null : (int) $row['family_id'];
				$state = QuestionState::SUSPENDED->value === (int) $row['state'] ? QuestionState::SUSPENDED->value : QuestionState::ACTIVE->value;
				if ( (int) $row['position'] !== $position || (int) $row['qtype'] !== $block->type->value || $state !== (int) $row['state'] || $stored !== $limit || (int) ( $row['is_required'] ?? 0 ) !== $required || $cat !== $category
					|| (int) ( $row['difficulty'] ?? 0 ) !== $block->difficulty || $skill !== $block->skill_id || $expected !== $block->expected_time || $fam !== $family ) {
					Db::query( SqlPart::of( 'UPDATE %i SET position = %d, qtype = %d, state = %d, ', Db::table( 'questions' ), $position, $block->type->value, $state )->add( $live )->add( SqlPart::of( ' WHERE id = %d', $question ) ) );
				}
				if ( $cat !== $category || $skill !== $block->skill_id ) {
					$skilled[] = $question;
				}
			}
			$ids[ $block->uuid ] = $question;
			$hash                = $block->version_hash();
			$display             = $block->display();
			$prev                = $versions[ $current ] ?? null;
			if ( 0 === $current || null === $prev || ! self::same_version( (string) $prev['key_hash'], isset( $snaps[ $current ] ), $block ) ) {
				$changes = 0;
				if ( null !== $prev ) {
					$snap    = $snaps[ $current ] ?? null;
					$changes = self::changes_of( QuestionKey::from_json( (string) $prev['answer_key'] ), (float) $prev['points'], (string) $prev['key_hash'], null === $snap ? null : QuestionDisplay::from_json( (string) $snap['display'] ), $block );
				}
				$derived = Derived::of_display( $display );
				$max     = (int) Db::value( 'SELECT COALESCE(MAX(version_no), 0) FROM %i WHERE question_id = %d FOR UPDATE', Db::table( 'question_versions' ), $question );
				Db::query(
					'INSERT INTO %i (question_id, version_no, points, answer_key, key_hash, changes, option_count, created_by, created_at) VALUES (%d, %d, %f, %s, %s, %d, %d, %d, %s)',
					Db::table( 'question_versions' ),
					$question,
					$max + 1,
					$block->points,
					$block->key->to_json(),
					$hash,
					$changes,
					$derived['option_count'],
					$actor->user_id,
					$now
				);
				$version = Db::insert_id();
				$epoch = null !== $prev && ( 0 !== ( $changes & ( VersionChange::TYPE->value | VersionChange::STRUCTURE->value ) ) || isset( $asked[ $block->uuid ] ) ) ? 1 : 0;
				Db::query( 'UPDATE %i SET version_id = %d, calib_epoch = calib_epoch + %d WHERE id = %d', Db::table( 'questions' ), $version, $epoch, $question );
				Db::query( "INSERT INTO %i (version_id, lang, display, display_hash, exact, reworded, frozen_at, updated_at, word_count, media) VALUES (%d, '', %s, %s, 1, 0, NULL, %s, %d, %d)", Db::table( 'question_snapshots' ), $version, $display->to_json(), $display->hash(), $now, $derived['word_count'], $derived['media'] );
				if ( $current > 0 ) {
					$freeze[ $current ] = $block->uuid;
				}
				$origin = null === $row ? ( $identities[ $block->uuid ]['origin_uuid'] ?? null ) : ( $row['origin_uuid'] ?? null );
				if ( null !== $origin && '' !== (string) $origin ) {
					$copies[ $question ] = $version;
				}
				$events[]    = new Event( Verb::QUESTION_VERSIONED, $actor, 0, 0, 0, 0, 0, (float) ( $max + 1 ), $question );
				$versioned[] = array(
					'question_id' => $question,
					'version_id'  => $version,
					'version_no'  => $max + 1,
					'changes'     => $changes,
				);
				++$created;
				continue;
			}
			$snap = $snaps[ $current ] ?? null;
			if ( null === $snap ) {
				if ( (string) $prev['key_hash'] !== $hash ) {
					Db::query( 'UPDATE %i SET key_hash = %s WHERE id = %d', Db::table( 'question_versions' ), $hash, $current );
				}
				$derived = Derived::of_display( $display );
				Db::query( "INSERT INTO %i (version_id, lang, display, display_hash, exact, reworded, frozen_at, updated_at, word_count, media) VALUES (%d, '', %s, %s, 1, 0, NULL, %s, %d, %d) ON DUPLICATE KEY UPDATE display = VALUES(display), display_hash = VALUES(display_hash), exact = 1, frozen_at = NULL, updated_at = VALUES(updated_at), word_count = VALUES(word_count), media = VALUES(media)", Db::table( 'question_snapshots' ), $current, $display->to_json(), $display->hash(), $now, $derived['word_count'], $derived['media'] );
				continue;
			}
			$unfreeze = null !== $snap['frozen_at'];
			if ( $unfreeze ) {
				Db::query( "DELETE FROM %i WHERE version_id = %d AND lang <> ''", Db::table( 'question_snapshots' ), $current );
			}
			if ( $unfreeze || (string) $snap['display_hash'] !== $display->hash() ) {
				$wording = (string) $snap['display_hash'] !== $display->hash();
				$derived = Derived::of_display( $display );
				Db::query( "UPDATE %i SET display = %s, display_hash = %s, exact = 1, frozen_at = NULL, reworded = reworded + %d, updated_at = %s, word_count = %d, media = %d WHERE version_id = %d AND lang = ''", Db::table( 'question_snapshots' ), $display->to_json(), $display->hash(), $wording ? 1 : 0, $now, $derived['word_count'], $derived['media'], $current );
				if ( $wording ) {
					$events[] = new Event( Verb::QUESTION_REWORDED, $actor, 0, 0, 0, 0, 0, (float) $prev['version_no'], $question );
					++$reworded;
				}
			}
		}
		$this->late_families( $late, $families, $ids, $existing );
		if ( array() !== $skilled ) {
			EffectiveSkill::recompute_questions( $skilled );
		}
		if ( array() !== $copies ) {
			Lineage::diverge_many( $copies );
		}
		$this->mirror_options( $blocks, $ids );
		$removed = 0;
		$skipped = count( $problems ) > 0;
		foreach ( $existing as $uuid => $row ) {
			if ( isset( $keep[ $uuid ] ) || self::REMOVED === (int) $row['state'] ) {
				continue;
			}
			if ( $skipped && $this->in_problem_block( (string) $uuid, $unit_id ) ) {
				continue;
			}
			Db::query( 'UPDATE %i SET state = %d WHERE id = %d', Db::table( 'questions' ), self::REMOVED, (int) $row['id'] );
			if ( (int) $row['version_id'] > 0 ) {
				$freeze[ (int) $row['version_id'] ] = (string) $uuid;
			}
			++$removed;
		}
		$this->freeze( $freeze, $translations, $now );
		( new EventWriter() )->record( ...$events );
		if ( array() !== $versioned ) {
			Transaction::after_commit(
				static function () use ( $versioned, $unit_id ): void {
					foreach ( $versioned as $v ) {
						do_action( 'rooster_lms_question_versioned', (int) $v['question_id'], (int) $v['version_id'], (int) $v['version_no'], (int) $v['changes'], $unit_id );
					}
					do_action(
						'rooster_lms_questions_versioned',
						array_map(
							static fn( array $v ): array => array(
								'question_id' => (int) $v['question_id'],
								'changes'     => (int) $v['changes'],
							),
							array_values( $versioned )
						),
						$unit_id
					);
				}
			);
		}
		return array(
			'status'           => 'synced',
			'questions'        => count( $blocks ),
			'versions_created' => $created,
			'reworded'         => $reworded,
			'removed'          => $removed,
			'versioned'        => array_map(
				static fn( array $v ): array => array(
					'question_id' => (int) $v['question_id'],
					'version_no'  => (int) $v['version_no'],
					'changes'     => (int) $v['changes'],
				),
				$versioned
			),
		);
	}

	public static function heads_in( array $blocks ): array {
		$named = array();
		foreach ( $blocks as $block ) {
			$named[ $block->uuid ] = $block->family;
		}
		return self::heads_of( $named );
	}

	public static function heads_of( array $named ): array {
		$out   = array();
		$heads = array();
		foreach ( $named as $uuid => $family ) {
			$head = $family;
			$seen = array( $uuid => true );
			while ( '' !== $head && isset( $named[ $head ] ) && '' !== $named[ $head ] && ! isset( $seen[ $head ] ) ) {
				$seen[ $head ] = true;
				$head          = $named[ $head ];
			}
			$head         = '' !== $head && isset( $named[ $head ] ) && $head !== $uuid ? $head : '';
			$out[ $uuid ] = $head;
			if ( '' !== $head ) {
				$heads[ $head ] = true;
			}
		}
		foreach ( array_keys( $heads ) as $head ) {
			if ( '' === $out[ $head ] ) {
				$out[ $head ] = $head;
			}
		}
		return $out;
	}

	private static function head_id( string $head, array $ids, array $existing ): int|null|false {
		if ( '' === $head ) {
			return null;
		}
		if ( isset( $ids[ $head ] ) ) {
			return $ids[ $head ];
		}
		return isset( $existing[ $head ] ) ? (int) $existing[ $head ]['id'] : false;
	}

	private function late_families( array $late, array $families, array $ids, array $existing ): void {
		$cases = array();
		$rows  = array();
		foreach ( $late as $uuid ) {
			$want = $ids[ $families[ $uuid ] ?? '' ] ?? null;
			$had  = $existing[ $uuid ]['family_id'] ?? null;
			$had  = null === $had ? null : (int) $had;
			$id   = $ids[ $uuid ] ?? 0;
			if ( $id <= 0 || $want === $had ) {
				continue;
			}
			$cases[] = null === $want ? SqlPart::of( 'WHEN %d THEN NULL', $id ) : SqlPart::of( 'WHEN %d THEN %d', $id, $want );
			$rows[]  = SqlPart::of( '%d', $id );
		}
		if ( array() === $cases ) {
			return;
		}
		Db::query(
			SqlPart::of( 'UPDATE %i SET family_id = CASE id ', Db::table( 'questions' ) )
				->add( SqlPart::join( ' ', $cases ) )
				->add( ' END WHERE id IN (' )
				->add( SqlPart::join( ', ', $rows ) )
				->add( ')' )
		);
	}

	private function freeze( array $versions, array $translations, string $now ): void {
		global $wpdb;
		if ( array() === $versions ) {
			return;
		}
		$ids = array_keys( $versions );
		Db::query( "UPDATE %i SET frozen_at = %s, updated_at = %s WHERE lang = '' AND frozen_at IS NULL AND version_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_snapshots' ), $now, $now ), $ids ) );
		$values = array();
		foreach ( $translations as $post_id => $lang ) {
			$texts = Services::question_parser()->texts( (int) $post_id );
			foreach ( $versions as $version_id => $uuid ) {
				if ( ! isset( $texts[ $uuid ] ) ) {
					continue;
				}
				$own      = QuestionDisplay::texts_of_post( $texts[ $uuid ] );
				$json     = QuestionDisplay::texts_json( $own );
				$values[] = SqlPart::of( '(%d, %s, %s, %s, 1, 0, %s, %s, %d, 0)', (int) $version_id, $lang, $json, sha1( $json ), $now, $now, Derived::words_of_texts( $own ) );
			}
		}
		if ( array() !== $values ) {
			Db::query(
				SqlPart::of( 'INSERT IGNORE INTO %i (version_id, lang, display, display_hash, exact, reworded, frozen_at, updated_at, word_count, media) VALUES ', Db::table( 'question_snapshots' ) )->add( SqlPart::join( ', ', $values ) )
			);
		}
	}

	private function translation_posts( int $unit_id, int $post_id ): array {
		$out = array();
		foreach ( Db::rows( "SELECT post_id, lang FROM %i WHERE object_type = %d AND object_id = %d AND lang <> '' ORDER BY lang /* outside-tx */", Db::table( 'object_posts' ), ObjectType::UNIT->value, $unit_id ) as $row ) {
			if ( (int) $row['post_id'] !== $post_id ) {
				$out[ (int) $row['post_id'] ] = (string) $row['lang'];
			}
		}
		return $out;
	}

	private function mirror_options( array $blocks, array $ids ): void {
		global $wpdb;
		if ( array() === $ids ) {
			return;
		}
		$have = array();
		foreach ( Db::rows( 'SELECT question_id, uuid, position, label, side FROM %i WHERE question_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY question_id, id FOR UPDATE', array_merge( array( Db::table( 'question_options' ) ), array_values( $ids ) ) ) as $row ) {
			$have[ (int) $row['question_id'] . ':' . (string) $row['uuid'] ] = $row;
		}
		$values = array();
		foreach ( $blocks as $block ) {
			$question = $ids[ $block->uuid ];
			foreach ( $block->options as $i => $option ) {
				$label = self::plain_label( (string) $option['label'] );
				$old   = $have[ $question . ':' . $option['uuid'] ] ?? null;
				if ( null !== $old && (int) $old['position'] === $i + 1 && (string) $old['label'] === $label && (int) $old['side'] === (int) $option['side'] ) {
					continue;
				}
				$values[] = SqlPart::of( '(%d, %s, %d, %s, %d)', $question, $option['uuid'], $i + 1, $label, (int) $option['side'] );
			}
		}
		if ( array() !== $values ) {
			Db::query(
				SqlPart::of( 'INSERT INTO %i (question_id, uuid, position, label, side) VALUES ', Db::table( 'question_options' ) )->add( SqlPart::join( ', ', $values ) )->add( ' ON DUPLICATE KEY UPDATE position = VALUES(position), label = VALUES(label), side = VALUES(side)' )
			);
		}
	}

	public static function plain_label( string $label ): string {
		return mb_substr( trim( wp_strip_all_tags( html_entity_decode( $label, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ), 0, 500 );
	}

	private function in_problem_block( string $uuid, int $unit_id ): bool {
		$home = (int) ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ]->home_post_id ?? 0 );
		if ( $home <= 0 ) {
			return false;
		}
		return isset( Services::question_parser()->texts( $home )[ $uuid ] );
	}
}
