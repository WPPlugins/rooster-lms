<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Assessment\QuestionBlock;
use RoosterLMS\Assessment\QuestionDisplay;
use RoosterLMS\Assessment\QuestionKey;
use RoosterLMS\Assessment\QuestionText;
use RoosterLMS\Assessment\QuestionType;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Domain\Services;
use RoosterLMS\H5P\QuestionTexts;

defined( 'ABSPATH' ) || exit;

final class QuestionCatalogue {

	public const UNITS_MAX = 2000;

	public static function units(): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows(
			'SELECT u.id, u.quiz_mode, u.home_post_id, p.post_title FROM %i u JOIN %i p ON p.ID = u.home_post_id WHERE u.unit_type = %d AND u.state = 1 AND p.post_type = %s AND p.post_status IN (%s, %s, %s, %s) ORDER BY p.post_title, u.id LIMIT %d',
			Db::table( 'units' ),
			$wpdb->posts,
			UnitType::QUIZ->value,
			PostTypes::QUIZ,
			'publish',
			'draft',
			'private',
			'future',
			self::UNITS_MAX
		) as $row ) {
			$out[ (int) $row['id'] ] = array(
				'title'   => '' !== trim( (string) $row['post_title'] ) ? (string) $row['post_title'] : __( '(no title)', 'rooster-lms' ),
				'mode'    => QuizMode::tryFrom( (int) $row['quiz_mode'] ) ?? QuizMode::GRADED,
				'post_id' => (int) $row['home_post_id'],
			);
		}
		return $out;
	}

	public static function rows( array $unit_ids ): array {
		$all   = self::units();
		$units = array_values( array_intersect( array_keys( $all ), array_map( 'intval', $unit_ids ) ) );
		if ( array() === $units ) {
			return array();
		}
		$draws      = self::draws( $units, $all );
		$courses    = self::courses( array_values( array_unique( array_merge( $units, ...array_values( $draws ) ) ) ) );
		$used_by    = array_map( static fn( array $quizzes ): array => array_map( static fn( int $quiz ): string => $all[ $quiz ]['title'], $quizzes ), $draws );
		$categories = Services::question_categories()->all( true );
		$order      = array_flip( $units );
		$found      = Db::rows( 'SELECT q.id, q.uuid, q.unit_id, q.position, q.category_id, q.difficulty, v.answer_key, s.display, s.exact FROM %i q JOIN %i v ON v.id = q.version_id JOIN %i s ON s.version_id = q.version_id AND s.lang = %s WHERE q.state = 1 AND q.unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') ORDER BY q.unit_id, q.position, q.id', array_merge( array( Db::table( 'questions' ), Db::table( 'question_versions' ), Db::table( 'question_snapshots' ), '' ), $units ) );
		$titles     = self::h5p_titles( $found );
		usort( $found, static fn( array $a, array $b ): int => array( $order[ (int) $a['unit_id'] ], (int) $a['position'], (int) $a['id'] ) <=> array( $order[ (int) $b['unit_id'] ], (int) $b['position'], (int) $b['id'] ) );
		$out    = array();
		$number = array();
		foreach ( $found as $row ) {
			$display = QuestionDisplay::from_json( (string) $row['display'], 1 === (int) $row['exact'] );
			if ( null === $display ) {
				continue;
			}
			$unit_id  = (int) $row['unit_id'];
			$category = null === $row['category_id'] ? 0 : (int) $row['category_id'];
			$q        = new QuestionBlock( (string) $row['uuid'], $display->type, $display->points, QuestionKey::from_json( (string) $row['answer_key'] ), $display->options, $display->text, $display->explanation, 0, null, $display->meta, $category > 0 ? $category : null, (int) $row['difficulty'] );
			$text     = QuestionText::of( $q );
			$number[ $unit_id ] = ( $number[ $unit_id ] ?? 0 ) + 1;
			$base               = array(
				'id'           => (int) $row['id'],
				'uuid'         => $q->uuid,
				'unit_id'      => $unit_id,
				'unit'         => $all[ $unit_id ]['title'],
				'mode'         => $all[ $unit_id ]['mode']->label(),
				'courses'      => $courses[ $unit_id ] ?? array(),
				'used_by'      => $used_by[ $unit_id ] ?? array(),
				'in_course'    => self::in_course( $unit_id, $courses, $draws ),
				'position'     => $number[ $unit_id ],
				'type'         => $q->type->slug(),
				'type_label'   => $q->type->label(),
				'category'     => $category > 0 ? (string) ( $categories[ $category ]['name'] ?? '' ) : '',
				'points'       => $q->points,
				'difficulty'   => $q->difficulty,
				'question'     => $text['question'],
				'answers'      => $text['answers'],
				'answers_cell' => QuestionText::answers_cell( $text['answers'] ),
				'correct'      => $text['correct'],
				'explanation'  => $text['explanation'],
				'h5p'          => (int) ( $q->meta['h5p']['content_id'] ?? 0 ),
				'library'      => (string) ( $q->meta['h5p']['library'] ?? '' ),
				'part'         => 0,
				'h5p_key'      => '',
				'h5p_pending'  => false,
			);
			if ( QuestionType::H5P !== $q->type || null === $q->key->h5p ) {
				$out[] = $base;
				continue;
			}
			$content             = (int) $q->key->h5p['content_id'];
			$base['h5p_key']     = QuestionTexts::key( $content, (string) $q->key->h5p['hash'] );
			$base['question']    = '' !== $base['question'] ? $base['question'] : (string) ( $titles[ $content ] ?? '' );
			$items               = QuestionTexts::items( $base['h5p_key'] );
			$base['h5p_pending'] = null === $items;
			$parts               = null === $items ? array() : QuestionTexts::texts( $items );
			if ( array() === $parts ) {
				$out[] = $base;
				continue;
			}
			foreach ( $parts as $k => $part ) {
				$out[] = array(
					'part'         => $k + 1,
					'question'     => '' !== $part['question'] ? $part['question'] : $base['question'],
					'answers'      => $part['answers'],
					'answers_cell' => QuestionText::answers_cell( $part['answers'] ),
					'correct'      => $part['correct'],
					'library'      => '' !== $part['library'] ? $part['library'] : $base['library'],
				) + $base;
			}
		}
		return $out;
	}

	private static function h5p_titles( array $found ): array {
		$ids = array();
		foreach ( $found as $row ) {
			if ( str_contains( (string) $row['answer_key'], '"h5p"' ) ) {
				$h5p = QuestionKey::from_json( (string) $row['answer_key'] )->h5p;
				if ( null !== $h5p ) {
					$ids[] = (int) $h5p['content_id'];
				}
			}
		}
		return QuestionTexts::titles( $ids );
	}

	private static function courses( array $units ): array {
		global $wpdb;
		$out = array();
		foreach ( Db::rows( 'SELECT DISTINCT i.unit_id, p.post_title FROM %i i JOIN %i c ON c.id = i.course_id AND c.state = 1 JOIN %i p ON p.ID = c.home_post_id WHERE i.state = 1 AND i.unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ') ORDER BY i.unit_id, p.post_title', array_merge( array( Db::table( 'items' ), Db::table( 'courses' ), $wpdb->posts ), $units ) ) as $row ) {
			$out[ (int) $row['unit_id'] ][] = (string) $row['post_title'];
		}
		return $out;
	}

	private static function draws( array $units, array $all ): array {
		$out   = array();
		$order = array_flip( array_keys( $all ) );
		foreach ( Db::rows( 'SELECT DISTINCT bank_unit_id, quiz_unit_id FROM %i WHERE bank_unit_id IN (' . implode( ',', array_fill( 0, count( $units ), '%d' ) ) . ')', array_merge( array( Db::table( 'question_draws' ) ), $units ) ) as $row ) {
			$quiz = (int) $row['quiz_unit_id'];
			if ( isset( $all[ $quiz ] ) ) {
				$out[ (int) $row['bank_unit_id'] ][] = $quiz;
			}
		}
		foreach ( $out as $bank => $quizzes ) {
			usort( $quizzes, static fn( int $a, int $b ): int => $order[ $a ] <=> $order[ $b ] );
			$out[ $bank ] = $quizzes;
		}
		return $out;
	}

	public static function in_course( int $unit, array $courses, array $draws ): bool {
		if ( array() !== ( $courses[ $unit ] ?? array() ) ) {
			return true;
		}
		foreach ( $draws[ $unit ] ?? array() as $quiz ) {
			if ( array() !== ( $courses[ $quiz ] ?? array() ) ) {
				return true;
			}
		}
		return false;
	}
}
