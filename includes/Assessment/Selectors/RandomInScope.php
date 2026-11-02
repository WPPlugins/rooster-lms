<?php

namespace RoosterLMS\Assessment\Selectors;

use RoosterLMS\Assessment\AnswerFact;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\NextQuestion;

defined( 'ABSPATH' ) || exit;

final class RandomInScope implements NextQuestion {

	public function next( Attempt $attempt, array $draw, array $served, ?AnswerFact $last ): ?array {
		unset( $attempt, $last );
		$pool = Scope::candidates( $draw, Scope::taken( $served ) );
		if ( array() === $pool ) {
			return null;
		}
		return array(
			'question_id' => $pool[ random_int( 0, count( $pool ) - 1 ) ],
			'context'     => array(
				'selector' => 'random_in_scope',
				'pool'     => count( $pool ),
			),
		);
	}
}
