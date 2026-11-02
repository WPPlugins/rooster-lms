<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuizSettings {

	public function __construct(
		public readonly ?int $pass_percent = null,
		public readonly ?int $max_attempts = null,
		public readonly ?int $time_limit_sec = null,
		public readonly bool $shuffle_questions = false,
		public readonly bool $shuffle_options = false,
		public readonly ReviewMode $review = ReviewMode::ANSWERS,
		public readonly bool $retake_after_pass = false,
		public readonly QuizMode $mode = QuizMode::GRADED,
		public readonly PolicyValues $policy = new PolicyValues(),
		public readonly bool $require_all = false,
		public readonly ?int $grade_scale_id = null,
		public readonly bool $widgets = true,
		public readonly bool $h5p_counts = true
	) {}

	public function quiz_level(): PolicyValues {
		return $this->policy->over( new PolicyValues( null, null, null, null, null, null, $this->review, $this->max_attempts ?? 0, $this->retake_after_pass ) );
	}

	public function rule(): AttemptRule {
		return new AttemptRule( $this->mode, $this->pass_percent );
	}

	public function with_q( bool $require_all, ?int $grade_scale_id ): self {
		return new self( $this->pass_percent, $this->max_attempts, $this->time_limit_sec, $this->shuffle_questions, $this->shuffle_options, $this->review, $this->retake_after_pass, $this->mode, $this->policy, $require_all, null !== $grade_scale_id && $grade_scale_id > 0 ? $grade_scale_id : null, $this->widgets, $this->h5p_counts );
	}

	public function settings_array(): array {
		$out = array(
			'shuffle_questions' => $this->shuffle_questions,
			'shuffle_options'   => $this->shuffle_options,
			'review'            => $this->review->value,
			'retake_after_pass' => $this->retake_after_pass,
		);
		if ( ! $this->policy->is_empty() ) {
			$out['policy'] = $this->policy->to_array( false );
		}
		if ( $this->require_all ) {
			$out['require_all'] = true;
		}
		if ( null !== $this->grade_scale_id && $this->grade_scale_id > 0 ) {
			$out['grade_scale_id'] = $this->grade_scale_id;
		}
		if ( ! $this->widgets ) {
			$out['widgets'] = false;
		}
		if ( ! $this->h5p_counts ) {
			$out['h5p_counts'] = false;
		}
		return $out;
	}

	public function result_of( float $score_pct ): QuizResult {
		return null === $this->pass_percent || $score_pct + 0.005 >= (float) $this->pass_percent ? QuizResult::PASSED : QuizResult::FAILED;
	}
}
