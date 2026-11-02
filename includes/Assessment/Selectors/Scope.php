<?php

namespace RoosterLMS\Assessment\Selectors;

use RoosterLMS\Assessment\Banks;
use RoosterLMS\Assessment\QuestionState;
use RoosterLMS\Assessment\QuizMode;
use RoosterLMS\Content\ObjectState;
use RoosterLMS\Content\UnitType;
use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class Scope {

	public static function candidates( array $draw, array $exclude, int $limit = 0 ): array {
		$bank = (int) ( $draw['bank_unit_id'] ?? 0 );
		if ( $bank <= 0 ) {
			return array();
		}
		$skill = (int) ( $draw['skill_id'] ?? 0 );
		$sql   = SqlPart::of( 'SELECT q.id FROM %i q JOIN %i u ON u.id = q.unit_id', Db::table( 'questions' ), Db::table( 'units' ) );
		if ( $skill > 0 ) {
			$sql = $sql->add( SqlPart::of( ' JOIN %i p ON p.descendant_id = q.eff_skill_id AND p.ancestor_id = %d', Db::table( 'skill_paths' ), $skill ) );
		}
		$sql = $sql->add( SqlPart::of( ' WHERE q.unit_id = %d AND u.unit_type = %d AND u.quiz_mode = %d AND u.state = %d AND q.state = %d AND q.version_id IS NOT NULL', $bank, UnitType::QUIZ->value, QuizMode::BANK->value, ObjectState::ACTIVE->value, QuestionState::ACTIVE->value ) );

		$category = (int) ( $draw['category_id'] ?? 0 );
		if ( $category > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND q.category_id = %d', $category ) );
		}
		$min = (int) ( $draw['difficulty_min'] ?? 0 );
		$max = (int) ( $draw['difficulty_max'] ?? 0 );
		if ( $min > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND IF(q.difficulty = 0, %d, q.difficulty) >= %d', Banks::DIFFICULTY_UNSET_AS, $min ) );
		}
		if ( $max > 0 ) {
			$sql = $sql->add( SqlPart::of( ' AND IF(q.difficulty = 0, %d, q.difficulty) <= %d', Banks::DIFFICULTY_UNSET_AS, $max ) );
		}
		$exclude = array_values( array_unique( array_filter( array_map( 'intval', $exclude ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() !== $exclude ) {
			$sql = $sql->add( ' AND q.id NOT IN (' )->add( SqlPart::in_list( $exclude ) )->add( ')' );
		}
		$sql = $sql->add( ' ORDER BY q.position, q.id' );
		if ( $limit > 0 ) {
			$sql = $sql->add( SqlPart::of( ' LIMIT %d', $limit ) );
		}
		return array_map( 'intval', Db::col( $sql ) );
	}

	public static function taken( array $served ): array {
		$out = array();
		foreach ( $served as $question_id => $answer ) {
			$out[] = (int) ( is_array( $answer ) && isset( $answer['question_id'] ) ? $answer['question_id'] : $question_id );
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}
}
