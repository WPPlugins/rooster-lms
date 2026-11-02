<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\ItemState;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;
use RoosterLMS\Data\Transaction;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class Banks {

	public const MAX_DRAWS = 20;

	public const MAX_COUNT = 200;

	public const DIFFICULTY_MAX = 5;

	public const DIFFICULTY_UNSET_AS = 3;

	public const KIND_RANDOM = 0;

	public const KIND_ADAPTIVE = 1;

	public const DEPTH_MIN = 5;

	private array $draws = array();

	public function draws( int $quiz_unit_id ): array {
		if ( ! isset( $this->draws[ $quiz_unit_id ] ) && true !== \RoosterLMS\Core\Settings::get( 'question_draws_in_use' ) ) {
			$this->draws[ $quiz_unit_id ] = array();
		}
		if ( ! isset( $this->draws[ $quiz_unit_id ] ) ) {
			$list = array();
			foreach ( Db::rows( 'SELECT id, bank_unit_id, category_id, count, position, kind, difficulty_min, difficulty_max, skill_id FROM %i WHERE quiz_unit_id = %d ORDER BY position, id', Db::table( 'question_draws' ), $quiz_unit_id ) as $row ) {
				$list[] = self::draw_row( $row );
			}
			$this->draws[ $quiz_unit_id ] = $list;
		}
		return $this->draws[ $quiz_unit_id ];
	}

	public function set_draws( int $quiz_unit_id, array $draws, Actor $actor ): array {
		$quiz = Services::unit_repo()->get_many( array( $quiz_unit_id ) )[ $quiz_unit_id ] ?? null;
		if ( null === $quiz || UnitType::QUIZ !== $quiz->type || QuizMode::BANK->value === $quiz->quiz_mode ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_a_quiz' ) );
		}
		Authorize::edit_post( $actor, (int) $quiz->home_post_id );
		if ( count( $draws ) > self::MAX_DRAWS ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'too_many' ) );
		}
		$clean  = array();
		$banks  = Services::unit_repo()->get_many( array_map( static fn( $d ): int => (int) ( is_array( $d ) ? ( $d['bank_unit_id'] ?? 0 ) : 0 ), $draws ) );
		$cats   = Services::question_categories()->all( true );
		$skills = null;
		foreach ( array_values( $draws ) as $i => $draw ) {
			$draw  = is_array( $draw ) ? $draw : array();
			$bank  = (int) ( $draw['bank_unit_id'] ?? 0 );
			$unit  = $banks[ $bank ] ?? null;
			$cat   = (int) ( $draw['category_id'] ?? 0 );
			$count = (int) ( $draw['count'] ?? 0 );
			$min   = (int) ( $draw['difficulty_min'] ?? 0 );
			$max   = (int) ( $draw['difficulty_max'] ?? 0 );
			$skill = (int) ( $draw['skill_id'] ?? 0 );
			$kind  = (int) ( $draw['kind'] ?? self::KIND_RANDOM );
			if ( null === $unit || UnitType::QUIZ !== $unit->type || QuizMode::BANK->value !== $unit->quiz_mode ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'not_a_bank' ) );
			}
			Authorize::edit_post( $actor, (int) $unit->home_post_id );
			if ( $cat > 0 && ! isset( $cats[ $cat ] ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'category' ) );
			}
			if ( $count < 1 || $count > self::MAX_COUNT ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'count' ) );
			}
			if ( $min < 0 || $max < 0 || $min > self::DIFFICULTY_MAX || $max > self::DIFFICULTY_MAX || ( $min > 0 && $max > 0 && $min > $max ) ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'band' ) );
			}
			if ( $skill > 0 ) {
				$skills ??= Services::skill_repo()->active();
				if ( ! isset( $skills[ $skill ] ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'skill' ) );
				}
			}
			if ( self::KIND_RANDOM !== $kind && self::KIND_ADAPTIVE !== $kind ) {
				DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'kind' ) );
			}
			$clean[] = array( $bank, $cat > 0 ? $cat : null, $count, $i + 1, $kind, $min, $max, $skill > 0 ? $skill : null );
		}
		if ( array() !== $clean && true !== \RoosterLMS\Core\Settings::get( 'question_draws_in_use' ) ) {
			\RoosterLMS\Core\Settings::update( array( 'question_draws_in_use' => true ) );
		}
		Transaction::run(
			static function () use ( $quiz_unit_id, $clean ): void {
				global $wpdb;
				Db::value( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Db::table( 'units' ), $quiz_unit_id );
				$scopes = array_values( array_unique( array_filter( array_map( static fn( array $d ): int => (int) $d[7], $clean ) ) ) );
				if ( array() !== $scopes && count( $scopes ) !== (int) Db::value( SqlPart::of( 'SELECT COUNT(*) FROM %i WHERE state = 1 AND id IN (', Db::table( 'skills' ) )->add( SqlPart::in_list( $scopes ) )->add( ') LOCK IN SHARE MODE' ) ) ) {
					DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'skill' ) );
				}
				Db::query( 'DELETE FROM %i WHERE quiz_unit_id = %d', Db::table( 'question_draws' ), $quiz_unit_id );
				$values = array();
				foreach ( $clean as $d ) {
					$values[] = SqlPart::of( '(%d, %d, ', $quiz_unit_id, $d[0] )
						->add( null === $d[1] ? SqlPart::of( 'NULL' ) : SqlPart::of( '%d', $d[1] ) )
						->add( ', %d, %d, %d, %d, %d, ', $d[2], $d[3], $d[4], $d[5], $d[6] )
						->add( null === $d[7] ? SqlPart::of( 'NULL' ) : SqlPart::of( '%d', $d[7] ) )
						->add( ')' );
				}
				if ( array() !== $values ) {
					Db::query( SqlPart::of( 'INSERT INTO %i (quiz_unit_id, bank_unit_id, category_id, count, position, kind, difficulty_min, difficulty_max, skill_id) VALUES ', Db::table( 'question_draws' ) )->add( SqlPart::join( ', ', $values ) ) );
				}
			}
		);
		unset( $this->draws[ $quiz_unit_id ] );
		return $this->draws( $quiz_unit_id );
	}

	public function draw( int $quiz_unit_id, array $exclude, bool $adaptive_at_random = false ): array {
		$draws = array_values( array_filter( $this->draws( $quiz_unit_id ), static fn( array $d ): bool => self::KIND_RANDOM === $d['kind'] || ( $adaptive_at_random && self::KIND_ADAPTIVE === $d['kind'] ) ) );
		if ( array() === $draws ) {
			return array();
		}
		$units  = Services::unit_repo()->get_many( array_map( static fn( array $d ): int => $d['bank_unit_id'], $draws ) );
		$taken  = array_fill_keys( array_map( 'intval', $exclude ), true );
		$out    = array();
		$facets = self::facets( $draws, $units );
		foreach ( $draws as $d ) {
			$bank = $units[ $d['bank_unit_id'] ] ?? null;
			if ( null === $bank || UnitType::QUIZ !== $bank->type || QuizMode::BANK->value !== $bank->quiz_mode || ! $bank->is_active() ) {
				continue;
			}
			$pool = array();
			foreach ( Services::quiz_repo()->questions( $bank->id ) as $q ) {
				if ( ! isset( $taken[ $q['id'] ] ) && ( null === $d['category_id'] || ( $q['category'] ?? 0 ) === $d['category_id'] ) && self::fits( $d, $facets[ $q['id'] ] ?? null ) ) {
					$pool[] = $q;
				}
			}
			foreach ( self::pick( $pool, $d['count'] ) as $q ) {
				$taken[ $q['id'] ] = true;
				$out[]             = $q;
			}
		}
		return $out;
	}

	public function adaptive( int $quiz_unit_id ): array {
		$out = array();
		foreach ( $this->draws( $quiz_unit_id ) as $d ) {
			if ( self::KIND_ADAPTIVE === $d['kind'] ) {
				$out[] = array( 'quiz_unit_id' => $quiz_unit_id ) + $d;
			}
		}
		return $out;
	}

	public static function filters( array $draw ): bool {
		return $draw['difficulty_min'] > 0 || $draw['difficulty_max'] > 0 || null !== $draw['skill_id'];
	}

	private static function facets( array $draws, array $units ): array {
		$banks  = array();
		$scopes = array();
		foreach ( $draws as $d ) {
			if ( ! self::filters( $d ) || ! isset( $units[ $d['bank_unit_id'] ] ) ) {
				continue;
			}
			$banks[ $d['bank_unit_id'] ] = $d['bank_unit_id'];
			if ( null !== $d['skill_id'] ) {
				$scopes[ $d['skill_id'] ] = $d['skill_id'];
			}
		}
		if ( array() === $banks ) {
			return array();
		}
		$join = array() === $scopes
			? SqlPart::of( '' )
			: SqlPart::of( ' LEFT JOIN %i p ON p.descendant_id = q.eff_skill_id AND q.eff_skill_id > 0 AND p.ancestor_id IN (', Db::table( 'skill_paths' ) )->add( SqlPart::in_list( array_values( $scopes ) ) )->add( ')' );
		$sql  = SqlPart::of( 'SELECT q.id, q.difficulty, ' )
			->add( array() === $scopes ? 'NULL AS scope' : 'p.ancestor_id AS scope' )
			->add( SqlPart::of( ' FROM %i q', Db::table( 'questions' ) ) )
			->add( $join )
			->add( ' WHERE q.unit_id IN (' )
			->add( SqlPart::in_list( array_values( $banks ) ) )
			->add( ') AND q.state = %d', QuestionState::ACTIVE->value );
		$out  = array();
		foreach ( Db::rows( $sql ) as $row ) {
			$id = (int) $row['id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'difficulty' => (int) $row['difficulty'],
					'scopes'     => array(),
				);
			}
			if ( null !== $row['scope'] ) {
				$out[ $id ]['scopes'][ (int) $row['scope'] ] = true;
			}
		}
		return $out;
	}

	public static function fits( array $draw, ?array $facets ): bool {
		if ( ! self::filters( $draw ) ) {
			return true;
		}
		if ( null === $facets ) {
			return false;
		}
		$difficulty = $facets['difficulty'] > 0 ? $facets['difficulty'] : self::DIFFICULTY_UNSET_AS;
		if ( ( $draw['difficulty_min'] > 0 && $difficulty < $draw['difficulty_min'] ) || ( $draw['difficulty_max'] > 0 && $difficulty > $draw['difficulty_max'] ) ) {
			return false;
		}
		return null === $draw['skill_id'] || isset( $facets['scopes'][ $draw['skill_id'] ] );
	}

	public static function pick( array $pool, int $count ): array {
		$pool = array_values( $pool );
		$n    = count( $pool );
		$k    = min( $count, $n );
		for ( $i = 0; $i < $k; $i++ ) {
			$j          = random_int( $i, $n - 1 );
			$tmp        = $pool[ $i ];
			$pool[ $i ] = $pool[ $j ];
			$pool[ $j ] = $tmp;
		}
		return array_slice( $pool, 0, max( 0, min( $count, $n ) ) );
	}

	public function banks( ?int $user_id = null ): array {
		$rows = Db::rows( 'SELECT id, home_post_id, state FROM %i WHERE unit_type = %d AND quiz_mode = %d ORDER BY id', Db::table( 'units' ), UnitType::QUIZ->value, QuizMode::BANK->value );
		if ( null !== $user_id && array() !== $rows ) {
			_prime_post_caches( array_values( array_filter( array_map( static fn( array $r ): int => (int) $r['home_post_id'], $rows ) ) ), false, false );
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => $user_id > 0 && (int) $r['home_post_id'] > 0 && \RoosterLMS\Domain\Users::can( $user_id, 'edit_post', (int) $r['home_post_id'] ) ) );
		}
		if ( array() === $rows ) {
			return array();
		}
		$ids    = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$counts = array();
		foreach ( Db::rows( 'SELECT unit_id, COALESCE(category_id, 0) AS cat, COUNT(*) AS n FROM %i WHERE state = 1 AND version_id IS NOT NULL AND unit_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY unit_id, cat', array_merge( array( Db::table( 'questions' ) ), $ids ) ) as $row ) {
			$counts[ (int) $row['unit_id'] ][ (int) $row['cat'] ] = (int) $row['n'];
		}
		$out = array();
		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$post  = (int) $row['home_post_id'];
			$out[] = array(
				'unit_id'    => $id,
				'post_id'    => $post,
				'title'      => $post > 0 ? html_entity_decode( (string) get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) : '',
				'state'      => (string) $row['state'],
				'questions'  => array_sum( $counts[ $id ] ?? array() ),
				'categories' => $counts[ $id ] ?? array(),
			);
		}
		return $out;
	}

	public function depth( int $unit_id, string $lang = '' ): array {
		$levels = range( 1, self::DIFFICULTY_MAX );
		$empty  = array_fill_keys( $levels, 0 );
		$counts = array();
		$unset  = array();
		foreach ( Db::rows( 'SELECT eff_skill_id, difficulty, COUNT(*) AS n FROM %i WHERE unit_id = %d AND state = %d AND version_id IS NOT NULL GROUP BY eff_skill_id, difficulty', Db::table( 'questions' ), $unit_id, QuestionState::ACTIVE->value ) as $row ) {
			$skill      = (int) $row['eff_skill_id'];
			$difficulty = (int) $row['difficulty'];
			$level      = $difficulty > 0 ? min( self::DIFFICULTY_MAX, $difficulty ) : self::DIFFICULTY_UNSET_AS;
			if ( ! isset( $counts[ $skill ] ) ) {
				$counts[ $skill ] = $empty;
			}
			$counts[ $skill ][ $level ] += (int) $row['n'];
			if ( 0 === $difficulty ) {
				$unset[ $skill ] = ( $unset[ $skill ] ?? 0 ) + (int) $row['n'];
			}
		}
		$repo  = Services::skill_repo();
		$names = $repo->names( array_keys( $counts ), $lang );
		$order = array();
		foreach ( $repo->tree() as $entry ) {
			if ( isset( $counts[ $entry['skill']->id ] ) ) {
				$order[] = $entry['skill']->id;
			}
		}
		foreach ( array_keys( $counts ) as $skill ) {
			if ( ! in_array( $skill, $order, true ) && 0 !== $skill ) {
				$order[] = $skill;
			}
		}
		if ( isset( $counts[0] ) ) {
			$order[] = 0;
		}
		$rows = array();
		$mix  = $empty;
		foreach ( $order as $skill ) {
			$cells = $counts[ $skill ];
			foreach ( $cells as $level => $n ) {
				$mix[ $level ] += $n;
			}
			$rows[] = array(
				'skill_id' => $skill,
				'name'     => 0 === $skill ? '' : ( $names[ $skill ] ?? '#' . $skill ),
				'path'     => 0 === $skill ? '' : $repo->path_label( $skill, $lang ),
				'total'    => array_sum( $cells ),
				'unset'    => $unset[ $skill ] ?? 0,
				'cells'    => $cells,
				'thin'     => array_values( array_filter( $levels, static fn( int $level ): bool => $cells[ $level ] < self::DEPTH_MIN ) ),
			);
		}
		return array(
			'unit_id'    => $unit_id,
			'total'      => array_sum( $mix ),
			'unset'      => array_sum( $unset ),
			'warn_below' => self::DEPTH_MIN,
			'mix'        => $mix,
			'rows'       => $rows,
		);
	}

	public static function check_settings( int $unit_id, QuizSettings $s ): void {
		if ( QuizMode::BANK === $s->mode && null !== Db::value( 'SELECT 1 FROM %i WHERE unit_id = %d AND state = %d LIMIT 1', Db::table( 'items' ), $unit_id, ItemState::ACTIVE->value ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'bank_placed' ) );
		}
		if ( null !== $s->grade_scale_id && null === Services::grade_scales()->get( $s->grade_scale_id ) ) {
			DomainError::raise( ErrorCode::INVALID, array( 'reason' => 'grade_scale' ) );
		}
	}

	public function forget_units( array $unit_ids ): void {
		$unit_ids = array_values( array_filter( array_map( 'intval', $unit_ids ) ) );
		if ( array() === $unit_ids ) {
			return;
		}
		Db::query( 'DELETE FROM %i WHERE quiz_unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ') OR bank_unit_id IN (' . implode( ',', array_fill( 0, count( $unit_ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_draws' ) ), $unit_ids, $unit_ids ) );
		$this->draws = array();
	}

	public static function bank_ids( array $unit_ids ): array {
		$out = array();
		foreach ( Services::unit_repo()->get_many( $unit_ids ) as $id => $unit ) {
			if ( UnitType::QUIZ === $unit->type && QuizMode::BANK->value === $unit->quiz_mode ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	private static function draw_row( array $row ): array {
		return array(
			'id'             => (int) $row['id'],
			'bank_unit_id'   => (int) $row['bank_unit_id'],
			'category_id'    => null === $row['category_id'] ? null : (int) $row['category_id'],
			'count'          => (int) $row['count'],
			'position'       => (int) $row['position'],
			'kind'           => (int) $row['kind'],
			'difficulty_min' => (int) $row['difficulty_min'],
			'difficulty_max' => (int) $row['difficulty_max'],
			'skill_id'       => null === $row['skill_id'] ? null : (int) $row['skill_id'],
		);
	}

	public function forget(): void {
		$this->draws = array();
	}
}
