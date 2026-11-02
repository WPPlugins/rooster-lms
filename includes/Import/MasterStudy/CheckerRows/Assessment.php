<?php

namespace RoosterLMS\Import\MasterStudy\CheckerRows;

use RoosterLMS\Data\Db;
use RoosterLMS\Import\ImportObject;
use RoosterLMS\Import\MasterStudy\Schema;
use RoosterLMS\Import\MasterStudy\Site;
use RoosterLMS\Import\MasterStudy\Steps\AssignmentsStep;
use RoosterLMS\Import\MasterStudy\Steps\GradeScalesStep;
use RoosterLMS\Import\MasterStudy\Steps\QuestionBankStep;

defined( 'ABSPATH' ) || exit;

final class Assessment {

	public static function rows( Site $site ): array {
		global $wpdb;
		$map = static fn( string $type, ImportObject $kind ): int => (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE source_lms = %s AND source_type = %s AND object_type = %d', Db::table( 'import_map' ), Schema::SOURCE, $type, $kind->value );
		$homes    = array_map( static fn( $g ): int => $g->home, $site->quizzes() );
		$required = 0;
		if ( array() !== $homes ) {
			$required = (int) Db::value( "SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = 'required_answers_ids' AND meta_value NOT IN ('', 'a:0:{}') AND post_id IN (" . implode( ',', array_fill( 0, count( $homes ), '%d' ) ) . ')', array_merge( array( $wpdb->postmeta ), $homes ) );
		}
		$with_required = (int) Db::value( 'SELECT COUNT(DISTINCT q.unit_id) FROM %i q JOIN %i m ON m.object_id = q.unit_id AND m.object_type = %d AND m.source_lms = %s AND m.source_type = %s WHERE q.is_required = 1', Db::table( 'questions' ), Db::table( 'import_map' ), ImportObject::UNIT->value, Schema::SOURCE, 'quiz' );
		$terms = (int) Db::value( 'SELECT COUNT(*) FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, QuestionBankStep::TAXONOMY );
		$assignments = (int) Db::value( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit', 'trash')", $wpdb->posts, AssignmentsStep::TYPE ) + $map( 'assignment_post', ImportObject::POST );
		$submissions = (int) Db::value( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('auto-draft', 'inherit', 'trash')", $wpdb->posts, AssignmentsStep::USER_TYPE );
		$bands    = count( GradeScalesStep::source()['bands'] );
		$imported = (int) Db::value( 'SELECT COUNT(*) FROM %i b JOIN %i m ON m.object_id = b.scale_id AND m.object_type = %d AND m.source_lms = %s', Db::table( 'grade_bands' ), Db::table( 'import_map' ), ImportObject::GRADE_SCALE->value, Schema::SOURCE );
		return array(
			self::row( 'quizzes_with_required_questions', $required, $with_required ),
			self::row( 'question_categories', $terms, $map( 'question_category', ImportObject::QUESTION_CATEGORY ) ),
			self::row( 'assignments', $assignments, $map( 'assignment', ImportObject::ASSIGNMENT ) ),
			self::row( 'assignment_submissions', $submissions, $map( 'submission', ImportObject::SUBMISSION ) ),
			self::row( 'grade_bands', $bands, $imported ),
		);
	}

	private static function row( string $check, int $expected, int $actual ): array {
		return array(
			'check'    => $check,
			'expected' => $expected,
			'actual'   => $actual,
			'ok'       => $expected === $actual ? 'yes' : 'no',
		);
	}
}
