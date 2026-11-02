<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class AttemptRule {

	public function __construct( public readonly QuizMode $mode = QuizMode::GRADED, public readonly ?int $pass_percent = null ) {}

	public static function of( Attempt $a ): self {
		return new self( $a->mode, $a->pass_percent );
	}

	public function result_of( ?float $score_pct ): QuizResult {
		if ( ! $this->mode->decides_result() ) {
			return QuizResult::NONE;
		}
		if ( null === $this->pass_percent ) {
			return QuizResult::PASSED;
		}
		return null !== $score_pct && $score_pct + 0.005 >= (float) $this->pass_percent ? QuizResult::PASSED : QuizResult::FAILED;
	}

	public static function consistent_pass( ?int $pass_percent, QuizResult $result, ?float $score_pct ): ?int {
		if ( null === $score_pct ) {
			return $pass_percent;
		}
		if ( QuizResult::PASSED === $result && null !== $pass_percent && $score_pct + 0.005 < (float) $pass_percent ) {
			return (int) floor( $score_pct + 0.005 );
		}
		if ( QuizResult::FAILED === $result && $score_pct + 0.005 < 100.0 && ( null === $pass_percent || $score_pct + 0.005 >= (float) $pass_percent ) ) {
			return (int) floor( $score_pct + 0.005 ) + 1;
		}
		return $pass_percent;
	}

	public function to_array(): array {
		return array(
			'mode'         => $this->mode->slug(),
			'pass_percent' => $this->pass_percent,
		);
	}
}
