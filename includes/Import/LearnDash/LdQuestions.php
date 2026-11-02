<?php

namespace RoosterLMS\Import\LearnDash;

use RoosterLMS\Assessment\QuestionParser;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Import\Lms\RawReader;
use RoosterLMS\Import\MasterStudy\QuizUuid;

defined( 'ABSPATH' ) || exit;

final class LdQuestions {

	public static function uuid( int $quiz, int $pro_id ): string {
		return QuizUuid::v5( QuizUuid::secret() . ':learndash:question:' . $quiz . ':' . $pro_id );
	}

	public static function part( int $quiz, int $pro_id, string $part ): string {
		return QuizUuid::v5( QuizUuid::secret() . ':learndash:question:' . $quiz . ':' . $pro_id . ':' . $part );
	}

	public static function answers( $raw ): array {
		$data = is_string( $raw ) ? RawReader::value( $raw ) : RawReader::object_to_array( $raw );
		$out  = array();
		foreach ( is_array( $data ) ? $data : array() as $obj ) {
			if ( ! is_array( $obj ) ) {
				continue;
			}
			$p = array();
			foreach ( $obj as $key => $value ) {
				$p[ ltrim( (string) $key, '_' ) ] = $value;
			}
			$out[] = array(
				'answer'  => is_scalar( $p['answer'] ?? null ) ? (string) $p['answer'] : '',
				'html'    => ! empty( $p['html'] ),
				'points'  => is_numeric( $p['points'] ?? null ) ? (float) $p['points'] : 0.0,
				'correct' => ! empty( $p['correct'] ),
				'sort'    => is_scalar( $p['sortString'] ?? null ) ? (string) $p['sortString'] : '',
			);
		}
		return $out;
	}

	public static function attrs( int $quiz, array $row, array $own, array &$notes ): ?array {
		$pro     = (int) ( $row['id'] ?? 0 );
		$type    = strtolower( (string) ( $row['answer_type'] ?? '' ) );
		$answers = self::answers( $row['answer_data'] ?? '' );
		$mine    = self::answers( $own['answer_data'] ?? '' );
		$mine    = count( $mine ) === count( $answers ) ? $mine : $answers;
		$label   = static fn( int $i, string $field = 'answer' ): string => self::rich( (string) ( $mine[ $i ][ $field ] ?? ( $answers[ $i ][ $field ] ?? '' ) ) );
		$points  = is_numeric( $row['points'] ?? null ) ? max( 0.0, min( 100.0, (float) $row['points'] ) ) : 1.0;
		$attrs   = array(
			'uuid'   => self::uuid( $quiz, $pro ),
			'points' => $points,
			'text'   => self::rich( (string) ( $own['question'] ?? '' ) ),
		);
		$msg     = array_filter( array( trim( (string) ( $own['correct_msg'] ?? '' ) ) ) );
		$wrong   = trim( (string) ( $own['incorrect_msg'] ?? '' ) );
		if ( '' !== $wrong && empty( $row['correct_same_text'] ) && ! in_array( $wrong, $msg, true ) ) {
			$msg[] = $wrong;
		}
		if ( array() !== $msg ) {
			$attrs['explanation'] = self::rich( implode( "\n\n", $msg ) );
		}
		if ( ! empty( $own['tip_enabled'] ) && '' !== trim( (string) ( $own['tip_msg'] ?? '' ) ) ) {
			$attrs['hint'] = self::rich( (string) $own['tip_msg'] );
		}
		if ( ! empty( $row['answer_points_activated'] ) && in_array( $type, array( 'single', 'multiple', 'sort_answer', 'matrix_sort_answer' ), true ) ) {
			$notes[] = 'answer_points';
		}
		switch ( $type ) {
			case 'single':
			case 'multiple':
				$correct = count( array_filter( $answers, static fn( array $a ): bool => $a['correct'] ) );
				$qtype   = 'multiple' === $type || $correct > 1 ? QuestionType::MULTIPLE : QuestionType::SINGLE;
				if ( 'single' === $type && $correct > 1 ) {
					$notes[] = 'single_several_correct';
				}
				$attrs['options'] = array();
				foreach ( $answers as $i => $a ) {
					$attrs['options'][] = array(
						'uuid'    => self::part( $quiz, $pro, 'o' . $i ),
						'label'   => $label( $i ),
						'correct' => $a['correct'],
					);
				}
				break;
			case 'free_answer':
				$qtype            = QuestionType::SHORT;
				$attrs['answers'] = self::lines( (string) ( $answers[0]['answer'] ?? '' ) );
				break;
			case 'sort_answer':
				$qtype            = QuestionType::ORDER;
				$attrs['options'] = array();
				foreach ( array_keys( $answers ) as $i ) {
					$attrs['options'][] = array(
						'uuid'    => self::part( $quiz, $pro, 'o' . $i ),
						'label'   => $label( $i ),
						'correct' => false,
					);
				}
				break;
			case 'matrix_sort_answer':
			case 'matrix_sort':
				$qtype          = QuestionType::MATCH;
				$attrs['pairs'] = array();
				foreach ( array_keys( $answers ) as $i ) {
					$attrs['pairs'][] = array(
						'uuid'       => self::part( $quiz, $pro, 'o' . $i ),
						'label'      => $label( $i ),
						'matchUuid'  => self::part( $quiz, $pro, 't' . $i ),
						'matchLabel' => $label( $i, 'sort' ),
					);
				}
				break;
			case 'cloze_answer':
				$qtype  = QuestionType::GAPS;
				$source = (string) ( $answers[0]['answer'] ?? '' );
				$source = str_contains( $source, '{' ) ? $source : (string) ( $row['question'] ?? '' );
				$local  = (string) ( $mine[0]['answer'] ?? '' );
				$cloze  = self::cloze( $source );
				$text   = self::cloze( str_contains( $local, '{' ) ? $local : $source );
				if ( $cloze['points'] ) {
					$notes[] = 'cloze_points';
				}
				if ( array() === $cloze['gaps'] ) {
					return null;
				}
				$intro         = self::rich( (string) ( $own['question'] ?? '' ) );
				$body          = self::rich( count( $text['gaps'] ) === count( $cloze['gaps'] ) ? $text['text'] : $cloze['text'] );
				$attrs['text'] = ( '' !== $intro && (string) ( $row['question'] ?? '' ) !== $source ) ? $intro . '<br>' . $body : $body;
				$attrs['gaps'] = array();
				foreach ( $cloze['gaps'] as $i => $variants ) {
					$attrs['gaps'][] = array(
						'uuid'    => self::part( $quiz, $pro, 'g' . $i ),
						'answers' => $variants,
						'number'  => null,
					);
				}
				break;
			case 'essay':
				$qtype = QuestionType::ESSAY;
				break;
			case 'assessment_answer':
				$qtype   = QuestionType::SINGLE;
				$items   = self::scale( (string) ( $answers[0]['answer'] ?? '' ) );
				$notes[] = 'assessment_as_single';
				if ( count( $items ) < 2 ) {
					return null;
				}
				$attrs['options'] = array();
				$last             = count( $items ) - 1;
				foreach ( $items as $i => $item ) {
					$attrs['options'][] = array(
						'uuid'    => self::part( $quiz, $pro, 'o' . $i ),
						'label'   => self::rich( $item ),
						'correct' => $i === $last,
					);
				}
				break;
			default:
				return null;
		}
		$attrs['qtype'] = $qtype->slug();
		return $attrs;
	}

	public static function cloze( string $text ): array {
		$gaps   = array();
		$points = false;
		$out    = (string) preg_replace_callback(
			'/\{([^}]*)\}/u',
			static function ( array $m ) use ( &$gaps, &$points ): string {
				$value = (string) $m[1];
				if ( 1 === preg_match( '/\|\s*\d+(?:\.\d+)?\s*$/', $value ) ) {
					$points = true;
					$value  = (string) preg_replace( '/\|\s*\d+(?:\.\d+)?\s*$/', '', $value );
				}
				$variants = array();
				if ( preg_match_all( '/\[([^\]]*)\]/u', $value, $v ) ) {
					foreach ( $v[1] as $variant ) {
						$variants[] = self::plain( $variant );
					}
				} else {
					$variants[] = self::plain( $value );
				}
				$gaps[] = array_values( array_unique( array_filter( $variants, static fn( string $s ): bool => '' !== $s ) ) );
				return '[[' . count( $gaps ) . ']]';
			},
			$text
		);
		return array(
			'text'   => $out,
			'gaps'   => $gaps,
			'points' => $points,
		);
	}

	public static function scale( string $text ): array {
		if ( 1 !== preg_match( '/\{(.*)\}/su', $text, $m ) || ! preg_match_all( '/\[([^\]]*)\]/u', $m[1], $v ) ) {
			return array();
		}
		return array_values( array_map( 'trim', $v[1] ) );
	}

	public static function lines( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$line = self::plain( (string) $line );
			if ( '' !== $line && ! in_array( $line, $out, true ) ) {
				$out[] = $line;
			}
		}
		return $out;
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

	public static function rich( string $raw ): string {
		return trim( wp_kses_post( $raw ) );
	}

	public static function plain( string $raw ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public static function strip( string $content ): string {
		return rtrim( (string) preg_replace( '#\s*<!-- wp:rooster-lms/question (?:(?!-->).)*?/-->#s', '', $content ) );
	}
}
