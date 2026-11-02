<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Assessment\AnswerVerdict;
use RoosterLMS\I18n\Format;

defined( 'ABSPATH' ) || exit;

final class AnswersViews {

	public const VIEWS = array( 'answers', 'learners' );

	public static function labels(): array {
		return array(
			'answers'  => __( 'Answers with learners', 'rooster-lms' ),
			'learners' => __( 'Learners with answers', 'rooster-lms' ),
		);
	}

	public static function columns(): array {
		return array(
			'answers'  => array(
				'position' => '#',
				'question' => __( 'Question', 'rooster-lms' ),
				'answer'   => __( 'Answer', 'rooster-lms' ),
				'right'    => __( 'Right', 'rooster-lms' ),
				'count'    => __( 'Learners', 'rooster-lms' ),
				'names'    => __( 'Who', 'rooster-lms' ),
			),
			'learners' => array(
				'learner'  => __( 'Learner', 'rooster-lms' ),
				'org'      => __( 'Organisation', 'rooster-lms' ),
				'cohort'   => __( 'Cohort', 'rooster-lms' ),
				'position' => '#',
				'question' => __( 'Question', 'rooster-lms' ),
				'answer'   => __( 'Answer', 'rooster-lms' ),
				'verdict'  => __( 'Result', 'rooster-lms' ),
				'points'   => __( 'Points', 'rooster-lms' ),
				'attempt'  => __( 'Attempt', 'rooster-lms' ),
				'date'     => __( 'Submitted', 'rooster-lms' ),
			),
		);
	}

	public static function groups( array $report ): array {
		$by = array();
		foreach ( $report['answers'] as $a ) {
			$texts = array() !== $a['chosen'] ? $a['chosen'] : array( '' !== $a['text'] ? $a['text'] : __( '(no answer)', 'rooster-lms' ) );
			foreach ( $texts as $text ) {
				$key                               = mb_strtolower( trim( $text ) );
				$by[ $a['question_id'] ][ $key ] ??= array(
					'text'     => $text,
					'right'    => array(),
					'learners' => array(),
				);
				$by[ $a['question_id'] ][ $key ]['learners'][ $a['user_id'] ] = true;
				$by[ $a['question_id'] ][ $key ]['right'][]                   = $a['verdict'];
			}
		}
		$out = array();
		foreach ( $report['questions'] as $q ) {
			$groups  = $by[ $q['id'] ] ?? array();
			$ordered = array();
			foreach ( $q['options'] as $option ) {
				$key             = mb_strtolower( trim( $option ) );
				$ordered[ $key ] = $groups[ $key ] ?? array(
					'text'     => $option,
					'right'    => array(),
					'learners' => array(),
				);
				unset( $groups[ $key ] );
			}
			uasort( $groups, static fn( array $x, array $y ): int => count( $y['learners'] ) <=> count( $x['learners'] ) );
			foreach ( $ordered + $groups as $group ) {
				$verdicts = array_unique( array_map( static fn( AnswerVerdict $v ): int => $v->value, $group['right'] ) );
				$right = array() !== $q['options']
					? in_array( $group['text'], $q['rights'], true )
					: ( array( AnswerVerdict::CORRECT->value ) === array_values( $verdicts ) );
				$out[] = array(
					'question' => $q,
					'text'     => $group['text'],
					'right'    => $right,
					'learners' => array_map( 'intval', array_keys( $group['learners'] ) ),
				);
			}
		}
		return $out;
	}

	public static function who( array $group, array $names ): array {
		$who = array_map( static fn( int $u ): string => (string) ( $names[ $u ] ?? '#' . $u ), $group['learners'] );
		natcasesort( $who );
		return array_values( $who );
	}

	public static function answer_row( array $group, array $who ): array {
		return array(
			'position' => (int) $group['question']['position'],
			'question' => (string) $group['question']['question'],
			'answer'   => (string) $group['text'],
			'right'    => $group['right'] ? __( 'Yes', 'rooster-lms' ) : '',
			'count'    => count( $group['learners'] ),
			'names'    => implode( ', ', $who ),
		);
	}

	public static function learner_row( array $answer, array $question, array $learner, string $name ): array {
		return array(
			'learner'  => $name,
			'org'      => (string) ( $learner['org'] ?? '' ),
			'cohort'   => (string) ( $learner['cohort'] ?? '' ),
			'position' => (int) $question['position'],
			'question' => (string) $question['question'],
			'answer'   => (string) $answer['text'],
			'verdict'  => $answer['verdict_label'] . ( $answer['withheld'] ? ' · ' . __( 'not released', 'rooster-lms' ) : '' ),
			'points'   => $answer['points'],
			'attempt'  => (int) $answer['attempt_no'],
			'date'     => null === $answer['submitted_at'] ? '' : Format::datetime( $answer['submitted_at'] ),
		);
	}

	public static function rows( string $view, array $report, array $names ): array {
		$out = array();
		if ( 'learners' !== $view ) {
			foreach ( self::groups( $report ) as $g ) {
				$out[] = self::answer_row( $g, self::who( $g, $names ) );
			}
			return $out;
		}
		$questions = array();
		foreach ( $report['questions'] as $q ) {
			$questions[ $q['id'] ] = $q;
		}
		foreach ( $report['answers'] as $a ) {
			if ( isset( $questions[ $a['question_id'] ] ) ) {
				$out[] = self::learner_row( $a, $questions[ $a['question_id'] ], $report['learners'][ $a['user_id'] ] ?? array(), (string) ( $names[ $a['user_id'] ] ?? '#' . $a['user_id'] ) );
			}
		}
		usort( $out, static fn( array $x, array $y ): int => array( mb_strtolower( $x['learner'] ), $x['position'], $x['attempt'] ) <=> array( mb_strtolower( $y['learner'] ), $y['position'], $y['attempt'] ) );
		return $out;
	}

	public static function sections( array $report, array $names, bool $learners, string $table = '', int $level = 2 ): string {
		if ( array() === $report['questions'] ) {
			return '<p>' . esc_html__( 'No submitted attempts in this scope yet.', 'rooster-lms' ) . '</p>';
		}
		$groups = array();
		foreach ( self::groups( $report ) as $g ) {
			$groups[ $g['question']['id'] ][] = $g;
		}
		$answers = array();
		foreach ( $report['answers'] as $a ) {
			$answers[ $a['question_id'] ][] = $a;
		}
		$class = '' === $table ? '' : ' class="' . esc_attr( $table ) . '"';
		$h     = (string) max( 2, min( 6, $level ) );
		$body  = '';
		foreach ( $report['questions'] as $q ) {
			$body .= '<section class="question"><h' . $h . '>' . esc_html( Format::number( $q['position'] ) . '. ' . $q['question'] ) . '</h' . $h . '>';
			if ( '' !== $q['correct'] ) {
				$body .= '<p class="right"><strong>' . esc_html__( 'Right answer:', 'rooster-lms' ) . '</strong> ' . esc_html( $q['correct'] ) . '</p>';
			}
			$rows = '';
			if ( $learners ) {
				$list = $answers[ $q['id'] ] ?? array();
				usort( $list, static fn( array $x, array $y ): int => strnatcasecmp( (string) ( $names[ $x['user_id'] ] ?? '' ), (string) ( $names[ $y['user_id'] ] ?? '' ) ) );
				foreach ( $list as $a ) {
					$rows .= '<tr><th scope="row">' . esc_html( (string) ( $names[ $a['user_id'] ] ?? '#' . $a['user_id'] ) ) . '</th><td>' . esc_html( '' !== $a['text'] ? $a['text'] : '—' ) . '</td><td class="v">' . esc_html( $a['verdict_label'] ) . '</td></tr>';
				}
			} else {
				foreach ( $groups[ $q['id'] ] ?? array() as $g ) {
					$rows .= '<tr><th scope="row">' . esc_html( $g['text'] ) . ( $g['right'] ? ' <span class="r">(' . esc_html__( 'right', 'rooster-lms' ) . ')</span>' : '' ) . '</th><td class="n">' . esc_html( Format::number( count( $g['learners'] ) ) ) . '</td><td>' . esc_html( implode( ', ', self::who( $g, $names ) ) ) . '</td></tr>';
				}
			}
			$body .= '' === $rows ? '<p class="none">' . esc_html__( 'Nobody answered it in this scope.', 'rooster-lms' ) . '</p>' : '<table' . $class . ' data-ra-legacy-table="the answers of one question on a page that prints question after question (the print page, the portal)"><tbody>' . $rows . '</tbody></table>';
			$body .= '</section>';
		}
		return $body;
	}
}
