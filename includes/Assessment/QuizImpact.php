<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Content\PostTypes;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Actor;
use RoosterLMS\Domain\Authorize;
use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Domain\Services;

defined( 'ABSPATH' ) || exit;

final class QuizImpact {

	public const ANSWER_CAP = 10000;

	public const QUESTION_CAP = 10;

	public function analyse( int $post_id, string $post_content, Actor $actor ): array {
		if ( PostTypes::QUIZ !== get_post_type( $post_id ) ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		Authorize::edit_post( $actor, $post_id );
		$out     = array(
			'status'    => 'new',
			'questions' => array(),
			'problems'  => array(),
		);
		$unit_id = Services::unit_repo()->id_for_post( $post_id );
		$unit    = $unit_id > 0 ? ( Services::unit_repo()->get_many( array( $unit_id ) )[ $unit_id ] ?? null ) : null;
		if ( null === $unit ) {
			if ( self::joins_translation( $post_id ) ) {
				$out['status'] = 'translation';
				return $out;
			}
			$out['problems'] = self::problems( Services::question_parser()->parse( $post_content, false )['problems'] );
			return $out;
		}
		if ( (int) $unit->home_post_id !== $post_id ) {
			$out['status'] = 'translation';
			return $out;
		}
		$out['status']   = 'home';
		$survey          = QuizMode::SURVEY->value === $unit->quiz_mode;
		$parsed          = Services::question_parser()->parse( $post_content, $survey );
		$out['problems'] = self::problems( $parsed['problems'] );
		$taken           = array();
		foreach ( $parsed['problems'] as $problem ) {
			$taken[ $problem->index ] = true;
		}
		$indexes = array();
		for ( $i = 0, $n = count( $parsed['blocks'] ) + count( $parsed['problems'] ); $i < $n; $i++ ) {
			if ( ! isset( $taken[ $i ] ) ) {
				$indexes[] = $i;
			}
		}
		$stored  = $this->stored( $unit_id );
		$counted = 0;
		$seen    = array();
		$classes = array();
		$markers = array();
		foreach ( $parsed['blocks'] as $k => $block ) {
			$seen[ $block->uuid ] = true;
			$row                  = $stored[ $block->uuid ] ?? null;
			$entry                = array(
				'uuid'                 => $block->uuid,
				'question_id'          => null === $row ? null : (int) $row['id'],
				'index'                => $indexes[ $k ] ?? $k,
				'change'               => 'new',
				'changes'              => array(),
				'from_type'            => null,
				'to_type'              => $block->type->slug(),
				'next_version_no'      => 1,
				'earlier_answers'      => 0,
				'learners'             => 0,
				'learners_capped'      => false,
				'open'                 => 0,
				'regrade'              => 'none',
				'reason'               => '',
				'translations_markers' => false,
			);
			if ( null === $row || null === $row['version_no'] ) {
				$out['questions'][] = $entry;
				continue;
			}
			$key                = QuestionKey::from_json( (string) $row['answer_key'] );
			$display            = null === $row['display'] ? null : QuestionDisplay::from_json( (string) $row['display'], 1 === (int) $row['exact'] );
			$entry['from_type'] = $key->type->slug();
			if ( ! QuizSync::same_version( (string) $row['key_hash'], null !== $display, $block ) ) {
				$entry['change']          = 'version';
				$entry['changes']         = VersionChange::slugs( QuizSync::changes_of( $key, (float) $row['points'], (string) $row['key_hash'], $display, $block ) );
				$entry['next_version_no'] = (int) $row['max_no'] + 1;
				if ( $counted < self::QUESTION_CAP ) {
					++$counted;
					list( $answered, $groups ) = $this->answered( (int) $row['id'] );
					$entry                     = array_merge( $entry, $answered );
				} else {
					$groups                   = array( (int) $row['version_id'] => 1 );
					$entry['earlier_answers'] = null;
					$entry['learners']        = null;
					$entry['open']            = null;
				}
				if ( array() !== $groups ) {
					$classes[ count( $out['questions'] ) ] = array( $block, $groups, (int) $row['version_id'], $key, $display );
				}
				if ( null !== $display && QuestionDisplay::marker_set( $display->text ) !== QuestionDisplay::marker_set( $block->text ) ) {
					$markers[] = count( $out['questions'] );
				}
			} else {
				$entry['change']          = null === $row['display_hash'] || (string) $row['display_hash'] !== $block->display()->hash() ? 'wording' : 'none';
				$entry['next_version_no'] = null;
			}
			$out['questions'][] = $entry;
		}
		$present = array_flip( QuestionParser::uuids( $post_content ) );
		foreach ( $stored as $uuid => $row ) {
			if ( isset( $seen[ $uuid ] ) || isset( $present[ $uuid ] ) || 1 !== (int) $row['state'] ) {
				continue;
			}
			$out['questions'][] = array(
				'uuid'                 => (string) $uuid,
				'question_id'          => (int) $row['id'],
				'index'                => null,
				'change'               => 'removed',
				'changes'              => array(),
				'from_type'            => null === $row['answer_key'] ? null : QuestionKey::from_json( (string) $row['answer_key'] )->type->slug(),
				'to_type'              => null,
				'next_version_no'      => null,
				'earlier_answers'      => null,
				'learners'             => null,
				'learners_capped'      => false,
				'open'                 => null,
				'regrade'              => 'none',
				'reason'               => '',
				'translations_markers' => false,
			);
		}
		$this->classify( $out['questions'], $classes );
		if ( array() !== $markers && $this->has_translations( $unit_id, $post_id ) ) {
			foreach ( $markers as $i ) {
				$out['questions'][ $i ]['translations_markers'] = true;
			}
		}
		return $out;
	}

	private function has_translations( int $unit_id, int $home ): bool {
		return null !== Db::value( "SELECT 1 FROM %i WHERE object_type = %d AND object_id = %d AND lang <> '' AND post_id <> %d LIMIT 1", Db::table( 'object_posts' ), \RoosterLMS\Content\ObjectType::UNIT->value, $unit_id, $home );
	}

	private static function problems( array $problems ): array {
		return array_map(
			static fn( ParseProblem $p ): array => array(
				'code'    => $p->code,
				'index'   => $p->index,
				'message' => $p->message(),
			),
			$problems
		);
	}

	private static function joins_translation( int $post_id ): bool {
		foreach ( \RoosterLMS\I18n\Providers::current()->post_translations( $post_id ) as $sibling ) {
			if ( (int) $sibling !== $post_id && Services::unit_repo()->id_for_post( (int) $sibling ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	private function classify( array &$questions, array $classes ): void {
		if ( array() === $classes ) {
			return;
		}
		$old = array();
		foreach ( $classes as $c ) {
			foreach ( array_keys( $c[1] ) as $version_id ) {
				if ( $version_id !== $c[2] ) {
					$old[] = $version_id;
				}
			}
		}
		$old = array_values( array_unique( $old ) );
		if ( array() !== $old ) {
			foreach ( Db::rows( "SELECT v.id, v.question_id, v.version_no, v.points, v.answer_key, s.display, s.exact FROM %i v LEFT JOIN %i s ON s.version_id = v.id AND s.lang = '' WHERE v.id IN (" . implode( ',', array_fill( 0, count( $old ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_versions' ), Db::table( 'question_snapshots' ) ), $old ) ) as $row ) {
				Services::quiz_repo()->prime_version( $row );
				if ( null === $row['display'] ) {
					Services::snapshots()->prime_missing( (int) $row['id'] );
				} else {
					Services::snapshots()->prime( (int) $row['id'], '', (string) $row['display'], 1 === (int) $row['exact'] );
				}
			}
		}
		$versions = array() === $old ? array() : Services::quiz_repo()->versions( $old );
		$displays = array() === $old ? array() : Services::snapshots()->home( $old );
		foreach ( $classes as $i => $c ) {
			list( $block, $counts, $current, $key, $display ) = $c;
			$tally = array();
			foreach ( $counts as $version_id => $n ) {
				if ( $version_id === $current ) {
					$class = self::regrade_class( $key, $display, $block );
				} elseif ( isset( $versions[ $version_id ] ) ) {
					$class = self::regrade_class( $versions[ $version_id ]['key'], $displays[ $version_id ] ?? null, $block );
				} else {
					continue;
				}
				$tally[] = array( $class[0], $class[1], $n );
			}
			if ( array() === $tally ) {
				continue;
			}
			list( $questions[ $i ]['regrade'], $questions[ $i ]['reason'] ) = self::sum_up( $tally );
		}
	}

	public static function sum_up( array $tally ): array {
		$classes = array_unique( array_column( $tally, 0 ) );
		if ( array( 'possible' ) === array_values( $classes ) ) {
			return array( 'possible', '' );
		}
		$reasons = array();
		foreach ( $tally as $t ) {
			if ( 'possible' !== $t[0] && '' !== $t[1] ) {
				$reasons[ $t[1] ] = ( $reasons[ $t[1] ] ?? 0 ) + $t[2];
			}
		}
		arsort( $reasons );
		$reason = (string) ( array_key_first( $reasons ) ?? '' );
		if ( array( 'impossible' ) === array_values( $classes ) ) {
			return array( 'impossible', $reason );
		}
		return array( 'partly', $reason );
	}

	public static function regrade_class( QuestionKey $key, ?QuestionDisplay $display, QuestionBlock $block ): array {
		if ( null === $display ) {
			if ( $key->type === $block->type && QuestionType::ESSAY !== $key->type && QuestionType::H5P !== $key->type ) {
				return $block->key->is_gradable() ? array( 'possible', '' ) : array( 'impossible', 'no_key' );
			}
			if ( QuestionType::H5P === $key->type || QuestionType::H5P === $block->type ) {
				return array( 'impossible', 'h5p' );
			}
			return array( 'impossible', QuestionType::ESSAY === $key->type || QuestionType::ESSAY === $block->type ? 'essay' : 'type_changed' );
		}
		$rule = TypeConversion::rule( $key, $display, $block->key, $block->display() );
		return match ( $rule['kind'] ) {
			'same', 'always' => array( 'possible', '' ),
			'per_response' => array( 'partly', $rule['reason'] ),
			default => array( 'impossible', $rule['reason'] ),
		};
	}

	private function stored( int $unit_id ): array {
		$out = array();
		foreach (
			Db::rows(

					"SELECT q.id, q.uuid, q.state, q.version_id, v.version_no, v.points, v.answer_key, v.key_hash, ( SELECT MAX(m.version_no) FROM %i m WHERE m.question_id = q.id ) AS max_no, s.display, s.display_hash, s.exact FROM %i q LEFT JOIN %i v ON v.id = q.version_id LEFT JOIN %i s ON s.version_id = q.version_id AND s.lang = '' WHERE q.unit_id = %d ORDER BY q.position, q.id",
					Db::table( 'question_versions' ),
					Db::table( 'questions' ),
					Db::table( 'question_versions' ),
					Db::table( 'question_snapshots' ),
					$unit_id

			) as $row
		) {
			$out[ (string) $row['uuid'] ] = $row;
		}
		return $out;
	}

	private function answered( int $question_id ): array {
		$rows   = Db::rows(

				"SELECT 't' AS part, 0 AS version_id, COUNT(*) AS n, COUNT(DISTINCT a.user_id) AS learners, COALESCE(SUM(a.status = %d), 0) AS open FROM ( SELECT attempt_id FROM %i WHERE question_id = %d LIMIT %d ) x JOIN %i a ON a.id = x.attempt_id UNION ALL SELECT 'g' AS part, version_id, COUNT(*) AS n, 0 AS learners, 0 AS open FROM %i WHERE question_id = %d AND (flags & %d) = 0 GROUP BY version_id",
				AttemptStatus::OPEN->value,
				Db::table( 'attempt_answers' ),
				$question_id,
				self::ANSWER_CAP + 1,
				Db::table( 'attempts' ),
				Db::table( 'attempt_answers' ),
				$question_id,
				AttemptRepository::KEEPS_GRADE

		);
		$row    = array();
		$groups = array();
		foreach ( $rows as $r ) {
			if ( 't' === $r['part'] ) {
				$row = $r;
			} else {
				$groups[ (int) $r['version_id'] ] = (int) $r['n'];
			}
		}
		$n      = (int) ( $row['n'] ?? 0 );
		$capped = $n > self::ANSWER_CAP;
		return array(
			array(
				'earlier_answers' => min( $n, self::ANSWER_CAP ),
				'learners'        => $capped ? min( self::ANSWER_CAP, (int) ( $row['learners'] ?? 0 ) ) : (int) ( $row['learners'] ?? 0 ),
				'learners_capped' => $capped,
				'open'            => (int) ( $row['open'] ?? 0 ),
			),
			$groups,
		);
	}
}
