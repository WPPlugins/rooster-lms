<?php

namespace RoosterLMS\Import\Tutor;

use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\QuizUuid;

defined( 'ABSPATH' ) || exit;

final class Questions {

	public const PLACEHOLDER = array( 'h5p', 'draw_image', 'pin_image', 'coordinates', 'scale' );

	public static function effective_type( array $q ): string {
		$type     = sanitize_key( (string) ( $q['question_type'] ?? '' ) );
		$settings = RawReader::value( (string) ( $q['question_settings'] ?? '' ) );
		$settings = is_array( $settings ) ? $settings : array();
		if ( 'multiple_choice' === $type && array_key_exists( 'has_multiple_correct_answer', $settings ) && '1' !== (string) $settings['has_multiple_correct_answer'] ) {
			return 'single_choice';
		}
		if ( 'matching' === $type && '1' === (string) ( $settings['is_image_matching'] ?? '' ) ) {
			return 'image_matching';
		}
		return $type;
	}

	public static function type( string $type, int $answers ): ?QuestionType {
		return match ( $type ) {
			'true_false' => 2 === $answers ? QuestionType::TRUE_FALSE : QuestionType::SINGLE,
			'single_choice' => QuestionType::SINGLE,
			'multiple_choice' => QuestionType::MULTIPLE,
			'fill_in_the_blank' => QuestionType::GAPS,
			'ordering' => QuestionType::ORDER,
			'matching', 'image_matching' => QuestionType::MATCH,
			'open_ended', 'short_answer' => QuestionType::ESSAY,
			'image_answering' => $answers > 1 ? QuestionType::GAPS : QuestionType::SHORT,
			default => null,
		};
	}

	public static function uuid( int $home ): string {
		return QuizUuid::v5( QuizUuid::secret() . ':tutor:question:' . $home );
	}

	public static function option( int $home, int $answer ): string {
		return QuizUuid::v5( QuizUuid::secret() . ':tutor:question:' . $home . ':' . $answer );
	}

	public static function target( int $home, int $answer ): string {
		return QuizUuid::v5( QuizUuid::secret() . ':tutor:question:' . $home . ':' . $answer . ':match' );
	}

	public static function gap( int $home, int $index ): string {
		return QuizUuid::v5( QuizUuid::secret() . ':tutor:question:' . $home . ':gap:' . $index );
	}

	public static function attrs( array $home, array $answers, ?array $own = null, array $own_ans = array() ): ?array {
		$tutor = self::effective_type( $home );
		$type  = self::type( $tutor, count( $answers ) );
		if ( null === $type ) {
			return null;
		}
		$id       = (int) $home['question_id'];
		$own      = null !== $own && self::effective_type( $own ) === $tutor ? $own : $home;
		$mine     = $own === $home || count( $own_ans ) !== count( $answers ) ? $answers : $own_ans;
		$text     = self::rich( (string) ( $own['question_title'] ?? '' ) );
		$desc     = self::rich( (string) ( $own['question_description'] ?? '' ) );
		$attr     = array(
			'uuid'        => self::uuid( $id ),
			'qtype'       => $type->slug(),
			'points'      => round( max( 0.0, min( 100.0, (float) ( $home['question_mark'] ?? 1 ) ) ), 2 ),
			'text'        => '' !== $desc ? trim( $text . '<br>' . $desc ) : $text,
			'explanation' => self::rich( (string) ( $own['answer_explanation'] ?? '' ) ),
		);
		$settings = RawReader::value( (string) ( $home['question_settings'] ?? '' ) );
		if ( is_array( $settings ) && RawReader::flag( $settings['answer_required'] ?? false ) ) {
			$attr['required'] = true;
		}
		$label = static fn( int $i, string $field = 'answer_title' ): string => self::rich( stripslashes( (string) ( ( '' !== trim( (string) ( $mine[ $i ][ $field ] ?? '' ) ) ? $mine[ $i ] : $answers[ $i ] )[ $field ] ?? '' ) ) );
		switch ( $type ) {
			case QuestionType::SINGLE:
			case QuestionType::MULTIPLE:
			case QuestionType::TRUE_FALSE:
			case QuestionType::ORDER:
				$attr['options'] = array();
				foreach ( $answers as $i => $a ) {
					$option = array(
						'uuid'    => self::option( $id, (int) $a['answer_id'] ),
						'label'   => $label( $i ),
						'correct' => QuestionType::ORDER !== $type && RawReader::flag( $a['is_correct'] ?? 0 ),
					);
					$image  = self::image( $a['image_id'] ?? 0 );
					if ( $image > 0 ) {
						$option['image'] = $image;
					}
					$attr['options'][] = $option;
				}
				break;
			case QuestionType::MATCH:
				$attr['pairs'] = array();
				$images        = 'image_matching' === $tutor;
				foreach ( $answers as $i => $a ) {
					$pair  = array(
						'uuid'       => self::option( $id, (int) $a['answer_id'] ),
						'label'      => $images ? '' : $label( $i ),
						'matchUuid'  => self::target( $id, (int) $a['answer_id'] ),
						'matchLabel' => $images ? $label( $i ) : $label( $i, 'answer_two_gap_match' ),
					);
					$image = self::image( $a['image_id'] ?? 0 );
					if ( $image > 0 ) {
						$pair['image'] = $image;
					}
					$attr['pairs'][] = $pair;
				}
				break;
			case QuestionType::GAPS:
				if ( 'image_answering' === $tutor ) {
					$markers = array();
					$gaps    = array();
					foreach ( $answers as $i => $a ) {
						$markers[] = '[[' . ( $i + 1 ) . ']]';
						$gaps[]    = array(
							'uuid'    => self::gap( $id, $i ),
							'answers' => array_values( array_filter( array( self::plain( (string) $a['answer_title'] ) ) ) ),
							'number'  => null,
						);
					}
					$attr['text'] = trim( $attr['text'] . ' ' . implode( ' ', $markers ) );
					$attr['gaps'] = $gaps;
					$image        = self::image( $answers[0]['image_id'] ?? 0 );
					if ( $image > 0 ) {
						$attr['image'] = $image;
					}
					break;
				}
				$key      = self::blanks( (string) ( $answers[0]['answer_title'] ?? '' ), (string) ( $answers[0]['answer_two_gap_match'] ?? '' ) );
				$local    = self::blanks( (string) ( $mine[0]['answer_title'] ?? '' ), (string) ( $mine[0]['answer_two_gap_match'] ?? '' ) );
				$sentence = count( $local['answers'] ) === count( $key['answers'] ) ? $local['text'] : $key['text'];
				$gaps     = array();
				foreach ( $key['answers'] as $i => $answer ) {
					$gaps[] = array(
						'uuid'    => self::gap( $id, $i ),
						'answers' => array_values( array_filter( array( $answer ) ) ),
						'number'  => null,
					);
				}
				$attr['text'] = '' !== $attr['text'] ? $attr['text'] . '<br>' . self::rich( $sentence ) : self::rich( $sentence );
				$attr['gaps'] = $gaps;
				break;
			case QuestionType::SHORT:
				$attr['answers'] = array_values( array_filter( array( self::plain( (string) ( $answers[0]['answer_title'] ?? '' ) ) ) ) );
				$image           = self::image( $answers[0]['image_id'] ?? 0 );
				if ( $image > 0 ) {
					$attr['image'] = $image;
				}
				break;
			case QuestionType::ESSAY:
				break;
			default:
				return null;
		}
		return $attr;
	}

	public static function blanks( string $sentence, string $answers ): array {
		$list = array_map( static fn( string $a ): string => self::plain( $a ), explode( '|', stripslashes( $answers ) ) );
		$n    = 0;
		$text = (string) preg_replace_callback(
			'/\{dash\}/',
			static function () use ( &$n ): string {
				++$n;
				return '[[' . $n . ']]';
			},
			stripslashes( $sentence )
		);
		return array(
			'text'    => $text,
			'answers' => array_slice( array_pad( $list, $n, '' ), 0, $n ),
		);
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
		if ( ! str_contains( $content, '<!-- wp:rooster-lms/question ' ) ) {
			return $content;
		}
		return rtrim( (string) preg_replace( '#\s*<!-- wp:rooster-lms/question (?:(?!-->).)*?/-->#s', '', $content ) );
	}

	public static function rich( string $raw ): string {
		return trim( wp_kses_post( $raw ) );
	}

	public static function plain( string $raw ): string {
		return trim( html_entity_decode( wp_strip_all_tags( stripslashes( $raw ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public static function image( $value ): int {
		$id = RawReader::int( $value );
		return $id > 0 && 'attachment' === get_post_type( $id ) ? $id : 0;
	}
}
