<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class AttemptStart {

	public function __construct(
		public readonly Attempt $attempt,
		public readonly bool $resumed,
		public readonly QuizView $view,
		public readonly ?string $deadline_at,
		public readonly ?QuestionStep $step = null,
		public readonly ?EffectivePolicy $policy = null
	) {}
}
