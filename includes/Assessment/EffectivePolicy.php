<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class EffectivePolicy {

	public function __construct(
		public readonly Delivery $delivery,
		public readonly bool $allow_back,
		public readonly bool $timed,
		public readonly ?int $question_time_sec,
		public readonly int $time_factor,
		public readonly Disclosure $disclosure,
		public readonly ReviewMode $review,
		public readonly ?int $max_attempts,
		public readonly bool $retake_after_pass,
		public readonly AssessmentWindow $window,
		public readonly SealedProgress $sealed_progress,
		public readonly int $org_id,
		public readonly int $cohort_id,
		public readonly ?string $opens_at,
		public readonly ?string $closes_at,
		public readonly ?string $release_at,
		public readonly bool $class_release,
		public readonly array $sources,
		public readonly array $locks,
		public readonly array $extra = array(),
		public readonly bool $back_locked = false
	) {}

	public function extra( string $key ): mixed {
		return $this->extra[ $key ] ?? null;
	}

	public function forward_only(): bool {
		return Delivery::SEQUENTIAL !== $this->delivery
			|| ! $this->allow_back
			|| Disclosure::AFTER_EACH_QUESTION === $this->disclosure
			|| ( $this->timed && 0 !== $this->time_factor && null !== $this->question_time_sec );
	}

	public function in_window( string $now ): ?string {
		if ( WindowKind::NONE === $this->window->kind ) {
			return null;
		}
		if ( WindowKind::RELATIVE === $this->window->kind && null === $this->opens_at ) {
			return 'window_not_open';
		}
		if ( null !== $this->opens_at && $now < $this->opens_at ) {
			return 'window_not_open';
		}
		if ( null !== $this->closes_at && $now >= $this->closes_at ) {
			return 'window_closed';
		}
		return null;
	}

	public function limit_ms( ?int $own, QuestionType $type ): int {
		return $this->limit_ms_at( $own, $type, $this->time_factor );
	}

	public function limit_ms_at( ?int $own, QuestionType $type, int $factor ): int {
		if ( ! $this->timed || 0 === $factor || ! $type->is_timeable() ) {
			return 0;
		}
		$limit = $own ?? $this->question_time_sec;
		if ( null === $limit || $limit <= 0 ) {
			return 0;
		}
		return (int) ceil( $limit * $factor / 100 ) * 1000;
	}

	public function to_learner_array(): array {
		return array(
			'delivery'          => $this->delivery->slug(),
			'forward_only'      => $this->forward_only(),
			'timed'             => $this->timed && 0 !== $this->time_factor,
			'time_factor'       => $this->time_factor,
			'disclosure'        => $this->disclosure->slug(),
			'release_at'        => $this->release_at,
			'class_release'     => $this->class_release,
			'opens_at'          => $this->opens_at,
			'closes_at'         => $this->closes_at,
			'max_attempts'      => $this->max_attempts,
			'retake_after_pass' => $this->retake_after_pass,
			'sealed_progress'   => $this->sealed_progress->slug(),
		);
	}

	public function to_array(): array {
		$sources = array();
		foreach ( $this->sources as $field => $level ) {
			$sources[ $field ] = $level instanceof PolicyLevel ? $level->slug() : (string) $level;
		}
		return array(
			'delivery'          => $this->delivery->slug(),
			'allow_back'        => $this->allow_back,
			'forward_only'      => $this->forward_only(),
			'timed'             => $this->timed,
			'question_time_sec' => $this->question_time_sec,
			'time_factor'       => $this->time_factor,
			'disclosure'        => $this->disclosure->slug(),
			'review'            => $this->review->value,
			'max_attempts'      => $this->max_attempts,
			'retake_after_pass' => $this->retake_after_pass,
			'window'            => $this->window->to_array(),
			'sealed_progress'   => $this->sealed_progress->slug(),
			'org_id'            => $this->org_id,
			'cohort_id'         => $this->cohort_id,
			'opens_at'          => $this->opens_at,
			'closes_at'         => $this->closes_at,
			'release_at'        => $this->release_at,
			'class_release'     => $this->class_release,
			'sources'           => $sources,
			'locks'             => array_values( $this->locks ),
			'extra'             => (object) $this->extra,
			'back_locked'       => $this->back_locked,
		);
	}
}
