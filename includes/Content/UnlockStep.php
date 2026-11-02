<?php

namespace RoosterLMS\Content;

use RoosterLMS\Assessment\QuizCompletion;
use RoosterLMS\Progress\ProgressStatus;

defined( 'ABSPATH' ) || exit;

final class UnlockStep {

	public function __construct(
		public readonly UnlockCondition $kind,
		public readonly int $item_id = 0,
		public readonly bool $is_quiz = false,
		public readonly ?QuizCompletion $completion = null,
		public readonly ?ProgressStatus $status = null,
		public readonly ?UnlockExplanation $then = null,
		public readonly ?string $opens_at = null,
		public readonly int $days = 0,
		public readonly ?PrereqPath $path = null
	) {}
}
