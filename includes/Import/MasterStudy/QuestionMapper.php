<?php

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Assessment\QuestionType;

defined( 'ABSPATH' ) || exit;

final class QuestionMapper {

	public static function type( string $ms_type, array $answers ): ?QuestionType {
		return match ( strtolower( trim( $ms_type ) ) ) {
			'single_choice' => QuestionType::SINGLE,
			'multi_choice' => QuestionType::MULTIPLE,
			'true_false' => 2 === count( self::answers( $answers ) ) ? QuestionType::TRUE_FALSE : QuestionType::SINGLE,
			'fill_the_gap' => QuestionType::GAPS,
			'keywords' => count( self::answers( $answers ) ) > 1 ? QuestionType::GAPS : QuestionType::SHORT,
			'sortable' => QuestionType::ORDER,
			'item_match', 'image_match' => QuestionType::MATCH,
			default => null,
		};
	}

	public static function attrs( int $home, array $own, array $base, array $all ): ?array {
		$answers = self::answers( (array) ( $base['answers'] ?? array() ) );
		$type    = self::type( (string) ( $base['type'] ?? '' ), (array) ( $base['answers'] ?? array() ) );
		if ( null === $type ) {
			return null;
		}
		$mine  = strtolower( trim( (string) ( $own['type'] ?? '' ) ) ) === strtolower( trim( (string) ( $base['type'] ?? '' ) ) ) ? self::answers( (array) ( $own['answers'] ?? array() ) ) : $answers;
		$label = static function ( int $i, string $field = 'text' ) use ( $mine, $answers ): string {
			$text = (string) ( $mine[ $i ][ $field ] ?? '' );
			return self::rich( '' !== trim( $text ) ? $text : (string) ( $answers[ $i ][ $field ] ?? '' ) );
		};
		$title = self::rich( (string) ( $own['title'] ?? '' ) );
		$attrs = array(
			'uuid'        => QuizUuid::question( $home ),
			'qtype'       => $type->slug(),
			'points'      => 1,
			'text'        => $title,
			'explanation' => self::rich( (string) ( $own['explanation'] ?? '' ) ),
		);
		$hint  = self::rich( (string) ( $own['hint'] ?? '' ) );
		$hint  = '' !== $hint ? $hint : self::rich( (string) ( $base['hint'] ?? '' ) );
		if ( '' !== $hint ) {
			$attrs['hint'] = $hint;
		}
		$image = self::attachment( $own['image'] ?? null );
		$image = $image > 0 ? $image : self::attachment( $base['image'] ?? null );
		if ( $image > 0 ) {
			$attrs['image'] = $image;
		}
		$ms = strtolower( trim( (string) ( $base['type'] ?? '' ) ) );
		switch ( $type ) {
			case QuestionType::SINGLE:
			case QuestionType::MULTIPLE:
			case QuestionType::TRUE_FALSE:
			case QuestionType::ORDER:
				$attrs['options'] = array();
				foreach ( $answers as $i => $answer ) {
					$option = array(
						'uuid'    => QuizUuid::option( $home, $i ),
						'label'   => $label( $i ),
						'correct' => QuestionType::ORDER !== $type && Reader::flag( $answer['isTrue'] ?? false ),
					);
					$image  = self::attachment( $answer['text_image'] ?? null );
					if ( $image > 0 ) {
						$option['image'] = $image;
					}
					$attrs['options'][] = $option;
				}
				break;
			case QuestionType::MATCH:
				$attrs['pairs'] = array();
				foreach ( $answers as $i => $answer ) {
					$pair  = array(
						'uuid'       => QuizUuid::option( $home, $i ),
						'label'      => $label( $i, 'question' ),
						'matchUuid'  => QuizUuid::target( $home, $i ),
						'matchLabel' => $label( $i ),
					);
					$left  = self::attachment( $answer['question_image'] ?? null );
					$right = self::attachment( $answer['text_image'] ?? null );
					if ( $left > 0 ) {
						$pair['image'] = $left;
					}
					if ( $right > 0 ) {
						$pair['matchImage'] = $right;
					}
					$attrs['pairs'][] = $pair;
				}
				break;
			case QuestionType::GAPS:
				if ( 'keywords' === $ms ) {
					$markers = array();
					$gaps    = array();
					foreach ( array_keys( $answers ) as $i ) {
						$markers[] = '[[' . ( $i + 1 ) . ']]';
						$gaps[]    = array(
							'uuid'    => QuizUuid::gap( $home, $i ),
							'answers' => self::union( $all, $i, null ),
							'number'  => null,
						);
					}
					$attrs['text'] = trim( $title . ' ' . implode( ' ', $markers ) );
					$attrs['gaps'] = $gaps;
					break;
				}
				$sentence = self::gaps( (string) ( $answers[0]['text'] ?? '' ) );
				$local    = self::gaps( (string) ( $mine[0]['text'] ?? '' ) );
				$sentence = count( $local['answers'] ) === count( $sentence['answers'] ) ? array(
					'text'    => $local['text'],
					'answers' => $sentence['answers'],
				) : $sentence;
				$gaps     = array();
				foreach ( array_keys( $sentence['answers'] ) as $i ) {
					$gaps[] = array(
						'uuid'    => QuizUuid::gap( $home, $i ),
						'answers' => self::union( $all, $i, count( $sentence['answers'] ) ),
						'number'  => null,
					);
				}
				$attrs['text'] = '' !== $title ? $title . '<br>' . self::rich( $sentence['text'] ) : self::rich( $sentence['text'] );
				$attrs['gaps'] = $gaps;
				break;
			case QuestionType::SHORT:
				$attrs['answers'] = self::union( $all, 0, null );
				break;
			default:
				return null;
		}
		return $attrs;
	}

	public static function attachment( $value ): int {
		if ( is_array( $value ) ) {
			$value = $value['id'] ?? null;
		}
		$id = is_numeric( $value ) ? (int) $value : 0;
		return $id > 0 && 'attachment' === get_post_type( $id ) ? $id : 0;
	}

	public static function block( array $attrs ): string {
		return serialize_block(
			array(
				'blockName'    => QuestionParser::BLOCK,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	public static function strip( string $content ): string {
		return rtrim( (string) preg_replace( '#\s*<!-- wp:rooster-lms/question (?:(?!-->).)*?/-->#s', '', $content ) );
	}

	public static function rich( string $raw ): string {
		return trim( wp_kses_post( GreekEntities::decode( $raw ) ) );
	}

	public static function plain( string $raw ): string {
		return trim( html_entity_decode( GreekEntities::decode( wp_strip_all_tags( $raw ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public static function gaps( string $sentence ): array {
		$answers = array();
		$text    = (string) preg_replace_callback(
			'/\|([^|]*)\|/u',
			static function ( array $m ) use ( &$answers ): string {
				$answers[] = (string) $m[1];
				return '[[' . count( $answers ) . ']]';
			},
			$sentence
		);
		return array(
			'text'    => $text,
			'answers' => $answers,
		);
	}

	private static function union( array $all, int $index, ?int $gaps ): array {
		$out = array();
		foreach ( $all as $answers ) {
			$answers = self::answers( (array) $answers );
			if ( null === $gaps ) {
				$value = self::plain( (string) ( $answers[ $index ]['text'] ?? '' ) );
			} else {
				$parsed = self::gaps( (string) ( $answers[0]['text'] ?? '' ) );
				if ( count( $parsed['answers'] ) !== $gaps ) {
					continue;
				}
				$value = self::plain( $parsed['answers'][ $index ] ?? '' );
			}
			if ( '' !== $value && ! in_array( $value, $out, true ) ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	public static function answers( array $answers ): array {
		return array_values( array_filter( $answers, 'is_array' ) );
	}
}
