<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\Assessment\QuestionBlock;
use RoosterLMS\Assessment\QuestionDisplay;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionText;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\H5P\QuestionTexts;
use RoosterLMS\I18n\Format;
use RoosterLMS\Orgs\OrgScope;

defined( 'ABSPATH' ) || exit;

final class AnswersReport {

	private const CHUNK = 500;

	public function read( int $item_id, int $org_id, int $cohort_id, OrgScope $scope, int $user_id = 0, bool $all = false ): array {
		$timing   = Services::timing_report();
		$item     = $timing->authorize( $item_id, $org_id, $cohort_id, $scope );
		$attempts = array();
		foreach ( $timing->chosen_attempts( $item, $org_id, $cohort_id, $user_id, $all, $timing->members_sql( $item, $org_id, $scope ), false ) as $attempt ) {
			$attempts[ $attempt['id'] ] = $attempt;
		}
		$rows = array();
		foreach ( array_chunk( array_keys( $attempts ), self::CHUNK ) as $ids ) {
			$rows = array_merge( $rows, Db::rows( 'SELECT attempt_id, question_id, version_id, response, verdict, points, position FROM %i WHERE attempt_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY attempt_id, position', array_merge( array( Db::table( 'attempt_answers' ) ), $ids ) ) );
		}
		$displays  = self::displays( array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['version_id'], $rows ) ) ) );
		$questions = self::questions( $item->unit_id, array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['question_id'], $rows ) ) ), $displays, $rows );
		$answers   = array();
		foreach ( $rows as $row ) {
			$attempt   = $attempts[ (int) $row['attempt_id'] ];
			$display   = $displays[ (int) $row['version_id'] ] ?? null;
			$response  = json_decode( (string) $row['response'], true );
			$text      = self::answer_text( $display, is_array( $response ) ? $response : array() );
			$verdict   = AnswerVerdict::tryFrom( (int) $row['verdict'] ) ?? AnswerVerdict::PENDING;
			$answers[] = array(
				'user_id'       => $attempt['user_id'],
				'attempt_id'    => $attempt['id'],
				'attempt_no'    => $attempt['attempt_no'],
				'question_id'   => (int) $row['question_id'],
				'text'          => $text['text'],
				'chosen'        => $text['chosen'],
				'verdict'       => $verdict,
				'verdict_label' => $verdict->label(),
				'points'        => null === $row['points'] ? null : (float) $row['points'],
				'withheld'      => $attempt['withheld'],
				'submitted_at'  => $attempt['submitted_at'],
			);
		}
		return array(
			'questions' => $questions,
			'learners'  => self::learners( $attempts ),
			'answers'   => $answers,
		);
	}

	public static function answer_text( ?QuestionDisplay $d, array $r ): array {
		if ( array() === $r ) {
			return array(
				'text'   => '',
				'chosen' => array(),
			);
		}
		$labels = array(
			0 => array(),
			1 => array(),
		);
		foreach ( null === $d ? array() : $d->options as $option ) {
			if ( is_array( $option ) && is_string( $option['uuid'] ?? null ) ) {
				$side = min( 1, max( 0, (int) ( $option['side'] ?? 0 ) ) );
				$labels[ $side ][ strtolower( $option['uuid'] ) ] = QuestionText::plain( (string) ( $option['label'] ?? '' ) );
			}
		}
		$label  = static fn( $uuid, int $side = 0 ): string => $labels[ $side ][ strtolower( (string) $uuid ) ] ?? (string) $uuid;
		$type   = null === $d ? null : $d->type;
		$chosen = array();
		$text   = '';
		if ( isset( $r['o'] ) && is_string( $r['o'] ) ) {
			$chosen = array( $label( $r['o'] ) );
			$text   = $chosen[0];
		} elseif ( isset( $r['o'] ) && is_array( $r['o'] ) ) {
			$picked = array_map( $label, array_values( $r['o'] ) );
			if ( QuestionType::ORDER === $type ) {
				$text = implode( '; ', array_map( static fn( int $i, string $t ): string => Format::number( $i + 1 ) . '. ' . $t, array_keys( $picked ), $picked ) );
			} else {
				$chosen = $picked;
				$text   = implode( '; ', $picked );
			}
		} elseif ( isset( $r['m'] ) && is_array( $r['m'] ) ) {
			$text = self::pairs( $r['m'], $label );
		} elseif ( isset( $r['z'] ) && is_array( $r['z'] ) ) {
			$text = self::pairs( $r['z'], $label );
		} elseif ( isset( $r['g'] ) && is_array( $r['g'] ) ) {
			$lines = array();
			foreach ( null === $d ? array_keys( $r['g'] ) : $d->gaps as $n => $gap ) {
				$lines[] = sprintf(
					/* translators: 1: the gap's number, 2: what the learner wrote in it. */
					__( 'Gap %1$s: %2$s', 'rooster-lms' ),
					Format::number( $n + 1 ),
					is_scalar( $r['g'][ $gap ] ?? null ) ? QuestionText::plain( (string) $r['g'][ $gap ] ) : '—'
				);
			}
			$text = implode( '; ', $lines );
		} elseif ( isset( $r['t'] ) && is_scalar( $r['t'] ) ) {
			$text = QuestionText::plain( (string) $r['t'] );
		} elseif ( isset( $r['r'] ) && is_numeric( $r['r'] ) ) {
			$text = Format::number( (int) $r['r'] );
		} elseif ( isset( $r['w'] ) && is_array( $r['w'] ) ) {
			$parts = array_map( 'strval', (array) ( null === $d ? array() : ( $d->meta['words'] ?? array() ) ) );
			$text  = implode( ', ', array_filter( array_map( static fn( $i ): string => (string) ( $parts[ 2 * (int) $i + 1 ] ?? '' ), $r['w'] ), 'strlen' ) );
		} elseif ( isset( $r['k'] ) || isset( $r['p'] ) ) {
			$areas  = array_map( $label, (array) ( $r['k'] ?? array() ) );
			$clicks = count( (array) ( $r['p'] ?? array() ) );
			$text   = array() !== $areas
				? implode( '; ', $areas )
				/* translators: %s: number of places clicked on the image. */
				: sprintf( _n( '%s place clicked', '%s places clicked', $clicks, 'rooster-lms' ), Format::number( $clicks ) );
		} elseif ( isset( $r['h'] ) && is_array( $r['h'] ) ) {
			return self::h5p_text( $r['h'] );
		}
		return array(
			'text'   => $text,
			'chosen' => $chosen,
		);
	}

	private static function h5p_text( array $h ): array {
		$response = is_scalar( $h['response'] ?? null ) ? (string) $h['response'] : '';
		$choices  = array();
		foreach ( (array) ( $h['choices'] ?? array() ) as $choice ) {
			if ( is_array( $choice ) ) {
				$choices[] = array(
					'id'   => (string) ( $choice['id'] ?? '' ),
					'text' => QuestionText::plain( (string) ( $choice['description'] ?? '' ) ),
				);
			}
		}
		$text   = QuestionTexts::text(
			array(
				'question' => '',
				'type'     => (string) ( $h['type'] ?? '' ),
				'library'  => '',
				'choices'  => $choices,
				'targets'  => array(),
				'pattern'  => '' === $response ? array() : array( $response ),
			)
		);
		$picked = array_values( array_map( static fn( array $a ): string => $a['text'], array_filter( $text['answers'], static fn( array $a ): bool => $a['correct'] ) ) );
		$words  = '' !== $text['correct'] ? $text['correct'] : $response;
		return array(
			'text'   => $words,
			'chosen' => 'choice' === (string) ( $h['type'] ?? '' ) && array() !== $choices ? $picked : array(),
		);
	}

	private static function pairs( array $map, callable $label ): string {
		$out = array();
		foreach ( $map as $left => $right ) {
			$out[] = $label( $left, 0 ) . ' → ' . ( is_scalar( $right ) ? $label( $right, 1 ) : '—' );
		}
		return implode( '; ', $out );
	}

	private static function displays( array $versions ): array {
		$out = array();
		if ( array() === $versions ) {
			return $out;
		}
		foreach ( Db::rows( 'SELECT version_id, display, exact FROM %i WHERE lang = %s AND version_id IN (' . implode( ',', array_fill( 0, count( $versions ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_snapshots' ), '' ), $versions ) ) as $row ) {
			$display = QuestionDisplay::from_json( (string) $row['display'], 1 === (int) $row['exact'] );
			if ( null !== $display ) {
				$out[ (int) $row['version_id'] ] = $display;
			}
		}
		return $out;
	}

	private static function questions( int $unit_id, array $ids, array $displays, array $rows ): array {
		if ( array() === $ids ) {
			return array();
		}
		$found = array();
		foreach ( Db::rows( 'SELECT q.id, q.uuid, q.unit_id, q.position, v.answer_key, s.display, s.exact FROM %i q JOIN %i v ON v.id = q.version_id JOIN %i s ON s.version_id = q.version_id AND s.lang = %s WHERE q.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Db::table( 'questions' ), Db::table( 'question_versions' ), Db::table( 'question_snapshots' ), '' ), $ids ) ) as $row ) {
			$found[ (int) $row['id'] ] = $row;
		}
		$answered = array();
		foreach ( $rows as $row ) {
			$answered[ (int) $row['question_id'] ] ??= (int) $row['version_id'];
		}
		$out = array();
		foreach ( $ids as $id ) {
			$row     = $found[ $id ] ?? null;
			$display = null === $row ? ( $displays[ $answered[ $id ] ?? 0 ] ?? null ) : QuestionDisplay::from_json( (string) $row['display'], 1 === (int) $row['exact'] );
			if ( null === $display ) {
				continue;
			}
			$key    = null === $row ? QuestionKey::from_json( '{}' ) : QuestionKey::from_json( (string) $row['answer_key'] );
			$text   = QuestionText::of( new QuestionBlock( (string) ( $row['uuid'] ?? '' ), $display->type, $display->points, $key, $display->options, $display->text, $display->explanation, 0, null, $display->meta ) );
			$choice = in_array( $display->type, array( QuestionType::SINGLE, QuestionType::MULTIPLE, QuestionType::TRUE_FALSE ), true );
			$picks  = $choice ? array_column( $text['answers'], 'text' ) : array();
			$rights = $choice ? array_values( array_map( static fn( array $a ): string => $a['text'], array_filter( $text['answers'], static fn( array $a ): bool => $a['correct'] ) ) ) : array();
			$out[]  = array(
				'id'         => $id,
				'unit_id'    => null === $row ? 0 : (int) $row['unit_id'],
				'own'        => null !== $row && (int) $row['unit_id'] === $unit_id,
				'place'      => null === $row ? PHP_INT_MAX : (int) $row['position'],
				'type'       => $display->type->slug(),
				'type_label' => $display->type->label(),
				'question'   => $text['question'],
				'correct'    => $text['correct'],
				'options'    => $picks,
				'rights'     => $rights,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( $a['own'] ? 0 : 1, $a['unit_id'], $a['place'], $a['id'] ) <=> array( $b['own'] ? 0 : 1, $b['unit_id'], $b['place'], $b['id'] ) );
		foreach ( $out as $i => $question ) {
			$out[ $i ]['position'] = $i + 1;
			unset( $out[ $i ]['own'], $out[ $i ]['place'] );
		}
		return $out;
	}

	private static function learners( array $attempts ): array {
		$orgs   = array();
		$groups = array();
		$out    = array();
		foreach ( $attempts as $attempt ) {
			$org    = (int) $attempt['org_id'];
			$cohort = (int) $attempt['cohort_id'];
			if ( $org > 0 && ! isset( $orgs[ $org ] ) ) {
				$o            = Services::org_repo()->get( $org );
				$orgs[ $org ] = null === $o ? '' : (string) $o->name;
			}
			if ( $cohort > 0 && ! isset( $groups[ $cohort ] ) ) {
				$c                 = Services::cohort_repo()->get( $cohort );
				$groups[ $cohort ] = null === $c ? '' : (string) $c->name;
			}
			$out[ (int) $attempt['user_id'] ] ??= array(
				'user_id' => (int) $attempt['user_id'],
				'org'     => $org > 0 ? $orgs[ $org ] : '',
				'cohort'  => $cohort > 0 ? $groups[ $cohort ] : '',
			);
		}
		return $out;
	}
}
