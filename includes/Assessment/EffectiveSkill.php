<?php

namespace RoosterLMS\Assessment;

use RoosterLMS\Data\Db;
use RoosterLMS\Data\SqlPart;

defined( 'ABSPATH' ) || exit;

final class EffectiveSkill {

	public static function recompute_questions( array $question_ids ): int {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $question_ids ) ) ) );
		if ( array() === $ids ) {
			return 0;
		}
		return self::run( SqlPart::of( 'q.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids ) );
	}

	public static function recompute_category( int $category_id ): int {
		return self::run( SqlPart::of( 'q.category_id = %d', $category_id ) );
	}

	public static function recompute_skill( int $skill_id ): int {
		return self::run( SqlPart::of( '(q.eff_skill_id = %d OR q.skill_id = %d OR c.skill_id = %d)', $skill_id, $skill_id, $skill_id ) );
	}

	public static function recompute_all(): int {
		return self::run( SqlPart::of( '1 = 1' ) );
	}

	private static function run( SqlPart $scope ): int {
		return Db::query(
			SqlPart::of( 'UPDATE %i q LEFT JOIN %i c ON c.id = q.category_id SET q.eff_skill_id = COALESCE(q.skill_id, c.skill_id, 0) WHERE ', Db::table( 'questions' ), Db::table( 'question_categories' ) )
				->add( $scope )
				->add( ' AND q.eff_skill_id <> COALESCE(q.skill_id, c.skill_id, 0)' )
		);
	}
}
