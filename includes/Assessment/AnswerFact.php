<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class AnswerFact {

	public const SELECTION_FIXED    = 'fixed';
	public const SELECTION_RANDOM   = 'random';
	public const SELECTION_ADAPTIVE = 'adaptive';
	public const SELECTION_EXPLORE  = 'explore';
	public const SELECTION_ANCHOR   = 'anchor';
	public const SELECTION_HOLDOUT  = 'holdout';

	public const CONFIDENCE_NOT_ASKED = 0;
	public const CONFIDENCE_GUESSING  = 1;
	public const CONFIDENCE_THINK_SO  = 2;
	public const CONFIDENCE_SURE      = 3;

	public function __construct(
		public readonly int $attempt_id,
		public readonly int $user_id,
		public readonly int $item_id,
		public readonly int $unit_id,
		public readonly int $course_id,
		public readonly int $org_id,
		public readonly int $cohort_id,
		public readonly int $cycle,
		public readonly int $attempt_no,
		public readonly int $question_id,
		public readonly string $question_uuid,
		public readonly string $lineage_uuid,
		public readonly int $version_id,
		public readonly int $epoch,
		public readonly int $eff_skill_id,
		public readonly ?string $skill_uuid,
		public readonly int $seq,
		public readonly QuestionType $qtype,
		public readonly AnswerVerdict $verdict,
		public readonly ?float $points,
		public readonly float $max_points,
		public readonly ?float $scaled,
		public readonly array $response,
		public readonly int $response_ms,
		public readonly ?int $hidden_ms,
		public readonly ?int $first_input_ms,
		public readonly ?int $last_change_ms,
		public readonly int $changes,
		public readonly int $confidence,
		public readonly int $flags,
		public readonly int $limit_ms,
		public readonly QuizMode $mode,
		public readonly Delivery $delivery,
		public readonly Disclosure $disclosure,
		public readonly string $lang,
		public readonly int $device,
		public readonly string $answered_at,
		public readonly string $selection = self::SELECTION_FIXED,
		public readonly array $context = array()
	) {}

	public function timed_out(): bool {
		return 0 !== ( $this->flags & AttemptRepository::FLAG_TIMED_OUT );
	}

	public function helped(): bool {
		return 0 !== ( $this->flags & AttemptRepository::FLAG_HELP );
	}

	public function blank(): bool {
		return 0 !== ( $this->flags & AttemptRepository::FLAG_BLANK );
	}

	public function retry(): bool {
		return 0 !== ( $this->flags & AttemptRepository::FLAG_RETRY );
	}

	public function active_ms(): int {
		return max( 0, $this->response_ms - (int) ( $this->hidden_ms ?? 0 ) );
	}

	public function graded(): bool {
		return AnswerVerdict::PENDING !== $this->verdict;
	}
}
