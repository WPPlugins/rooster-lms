<?php

namespace RoosterLMS\Assessment\Selectors;

use RoosterLMS\Assessment\AnswerFact;
use RoosterLMS\Assessment\Attempt;
use RoosterLMS\Assessment\NextQuestion;

defined( 'ABSPATH' ) || exit;

final class FixedOrder implements NextQuestion {

	public const CONTEXT = array( 'selector' => 'fixed_order' );

	public static function after( array $pinned, int $seq ): ?int {
		$next = $seq + 1;
		foreach ( $pinned as $question_id => $answer ) {
			if ( (int) ( $answer['seq'] ?? 0 ) === $next && $next > 0 ) {
				return (int) $question_id;
			}
		}
		return null;
	}

	public function next( Attempt $attempt, array $draw, array $served, ?AnswerFact $last ): ?array {
		unset( $attempt, $last );
		$first = Scope::candidates( $draw, Scope::taken( $served ), 1 );
		if ( array() === $first ) {
			return null;
		}
		return array(
			'question_id' => $first[0],
			'context'     => self::CONTEXT,
		);
	}
}
