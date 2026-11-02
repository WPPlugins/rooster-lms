<?php

namespace RoosterLMS\Import\LearnPress;

use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\QuestionMapper;
use RoosterLMS\Import\MasterStudy\QuizUuid;

defined( 'ABSPATH' ) || exit;

final class Questions {

	public static function uuid( string $name ): string {
		return QuizUuid::v5( QuizUuid::secret() . ':learnpress:' . $name );
	}

	public static function question( int $home ): string {
		return self::uuid( 'question:' . $home );
	}

	public static function option( int $home, int $index ): string {
		return self::uuid( 'question:' . $home . ':' . $index );
	}

	public static function gap( int $home, int $index ): string {
		return self::uuid( 'question:' . $home . ':gap:' . $index );
	}

	public static function type( string $type, int $answers ): ?QuestionType {
		return match ( strtolower( trim( $type ) ) ) {
			'true_or_false' => 2 === $answers ? QuestionType::TRUE_FALSE : QuestionType::SINGLE,
			'single_choice' => QuestionType::SINGLE,
			'multi_choice' => QuestionType::MULTIPLE,
			'fill_in_blanks', 'fill_in_blank' => QuestionType::GAPS,
			'sorting_choice' => QuestionType::ORDER,
			default => null,
		};
	}

	public static function passage( string $passage, array $blanks ): array {
		$ids  = array();
		$list = array();
		$add  = static function ( array $blank, $fill, string $id ) use ( &$ids, &$list ): string {
			$fill   = '' !== trim( RawReader::str( $blank['fill'] ?? '' ) ) ? $blank['fill'] : $fill;
			$ids[]  = $id;
			$list[] = array( 'fill' => trim( html_entity_decode( wp_strip_all_tags( RawReader::str( $fill ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) + $blank;
			return '[[' . count( $ids ) . ']]';
		};
		if ( 1 === preg_match( '/\[fib\b/i', $passage ) ) {
			$text = (string) preg_replace_callback(
				'/\[fib\b([^\]]*)\]/i',
				static function ( array $m ) use ( $blanks, $add, &$ids ): string {
					$atts = shortcode_parse_atts( trim( rtrim( trim( $m[1] ), '/' ) ) );
					$atts = is_array( $atts ) ? $atts : array();
					$id   = RawReader::str( $atts['id'] ?? '' );
					return $add( '' !== $id && isset( $blanks[ $id ] ) ? $blanks[ $id ] : array(), $atts['fill'] ?? '', '' !== $id ? $id : (string) count( $ids ) );
				},
				$passage
			);
		} elseif ( str_contains( $passage, '{{blank}}' ) ) {
			$values = array_values( $blanks );
			$text   = (string) preg_replace_callback(
				'/\{\{blank\}\}/',
				static function () use ( $values, $add, &$ids ): string {
					$blank = $values[ count( $ids ) ] ?? array();
					return $add( $blank, $blank['fill'] ?? '', RawReader::str( $blank['id'] ?? count( $ids ) ) );
				},
				$passage
			);
		} else {
			$text = $passage;
		}
		return array(
			'text'   => $text,
			'ids'    => $ids,
			'blanks' => $list,
		);
	}

	public static function attrs( int $home, array $own, array $base ): array {
		$answers = array_values( (array) ( $base['answers'] ?? array() ) );
		$type    = self::type( (string) ( $base['type'] ?? '' ), count( $answers ) );
		if ( null === $type ) {
			return array(
				'attrs' => null,
				'notes' => array(),
			);
		}
		$mine  = strtolower( (string) ( $own['type'] ?? '' ) ) === strtolower( (string) ( $base['type'] ?? '' ) ) && count( (array) ( $own['answers'] ?? array() ) ) === count( $answers ) ? array_values( (array) $own['answers'] ) : $answers;
		$title = QuestionMapper::rich( (string) ( $own['title'] ?? '' ) );
		$body  = QuestionMapper::rich( (string) ( $own['content'] ?? '' ) );
		$mark  = isset( $base['mark'] ) && is_numeric( $base['mark'] ) ? round( max( 0.0, min( 100.0, (float) $base['mark'] ) ), 2 ) : 1.0;
		$attrs = array(
			'uuid'        => self::question( $home ),
			'qtype'       => $type->slug(),
			'points'      => $mark,
			'text'        => '' !== $body ? $title . '<br>' . $body : $title,
			'explanation' => QuestionMapper::rich( (string) ( '' !== trim( (string) ( $own['explanation'] ?? '' ) ) ? $own['explanation'] : ( $base['explanation'] ?? '' ) ) ),
		);
		$notes = array();
		if ( isset( $base['mark'] ) && is_numeric( $base['mark'] ) && (float) $base['mark'] > 100 ) {
			$notes[] = 'question_points_capped';
		}
		$hint = QuestionMapper::rich( (string) ( '' !== trim( (string) ( $own['hint'] ?? '' ) ) ? $own['hint'] : ( $base['hint'] ?? '' ) ) );
		if ( '' !== $hint ) {
			$attrs['hint'] = $hint;
		}
		if ( QuestionType::GAPS === $type ) {
			$first  = $answers[0] ?? array();
			$parsed = self::passage( (string) ( $first['title'] ?? '' ), (array) ( $base['blanks'][ (int) ( $first['id'] ?? 0 ) ] ?? array() ) );
			$local  = self::passage( (string) ( $mine[0]['title'] ?? '' ), (array) ( $own['blanks'][ (int) ( $mine[0]['id'] ?? 0 ) ] ?? array() ) );
			$text   = count( $local['ids'] ) === count( $parsed['ids'] ) ? $local['text'] : $parsed['text'];
			$gaps   = array();
			foreach ( $parsed['blanks'] as $i => $blank ) {
				$comparison = strtolower( RawReader::str( $blank['comparison'] ?? '' ) );
				$accepted   = 'any' === $comparison ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $blank['fill'] ) ), 'strlen' ) ) : array( (string) $blank['fill'] );
				if ( 'range' === $comparison ) {
					$notes[] = 'gap_range_as_text';
				}
				if ( RawReader::flag( $blank['match_case'] ?? '' ) ) {
					$notes[] = 'gap_case_folded';
				}
				$gaps[] = array(
					'uuid'    => self::gap( $home, (int) $i ),
					'answers' => array_values( array_unique( array_filter( $accepted, 'strlen' ) ) ),
					'number'  => null,
				);
			}
			if ( array() === $gaps ) {
				$notes[] = 'gap_without_blanks';
			}
			$attrs['text'] = trim( ( '' !== $title ? $title . '<br>' : '' ) . QuestionMapper::rich( $text ) );
			$attrs['gaps'] = $gaps;
		} else {
			$attrs['options'] = array();
			foreach ( $answers as $i => $answer ) {
				$label              = QuestionMapper::rich( (string) ( '' !== trim( (string) ( $mine[ $i ]['title'] ?? '' ) ) ? $mine[ $i ]['title'] : $answer['title'] ) );
				$attrs['options'][] = array(
					'uuid'    => self::option( $home, (int) $i ),
					'label'   => $label,
					'correct' => QuestionType::ORDER !== $type && ! empty( $answer['correct'] ),
				);
			}
		}
		return array(
			'attrs' => $attrs,
			'notes' => array_values( array_unique( $notes ) ),
		);
	}

	public static function block( array $attrs ): string {
		return QuestionMapper::block( $attrs );
	}

	public static function response( QuestionKey $key, int $home, $answered, array $answers, array $blanks ): array {
		$out   = array(
			'raw'      => is_scalar( $answered ) ? (string) $answered : $answered,
			'imported' => 1,
		);
		$index = array();
		foreach ( array_values( $answers ) as $i => $answer ) {
			$index[ (string) $answer['value'] ] = $i;
		}
		$values = is_array( $answered ) ? array_values( $answered ) : ( '' === RawReader::str( $answered ) ? array() : array( (string) $answered ) );
		switch ( $key->type ) {
			case QuestionType::SINGLE:
			case QuestionType::TRUE_FALSE:
				if ( isset( $values[0] ) && is_scalar( $values[0] ) && isset( $index[ (string) $values[0] ] ) ) {
					$out['o'] = self::option( $home, $index[ (string) $values[0] ] );
				}
				break;
			case QuestionType::MULTIPLE:
			case QuestionType::ORDER:
				$list = array();
				foreach ( $values as $value ) {
					if ( is_scalar( $value ) && isset( $index[ (string) $value ] ) ) {
						$list[] = self::option( $home, $index[ (string) $value ] );
					}
				}
				if ( count( $list ) === count( $values ) && array() !== $list ) {
					$out['o'] = $list;
				}
				break;
			case QuestionType::GAPS:
				$g = array();
				foreach ( array_values( $key->gaps ) as $i => $gap ) {
					$id = $blanks[ $i ] ?? null;
					if ( is_array( $answered ) && null !== $id && array_key_exists( $id, $answered ) && is_scalar( $answered[ $id ] ) ) {
						$g[ (string) $gap['uuid'] ] = (string) $answered[ $id ];
					} elseif ( isset( $values[ $i ] ) && is_scalar( $values[ $i ] ) ) {
						$g[ (string) $gap['uuid'] ] = (string) $values[ $i ];
					}
				}
				if ( array() !== $g ) {
					$out['g'] = $g;
				}
				break;
			default:
				break;
		}
		return $out;
	}
}
