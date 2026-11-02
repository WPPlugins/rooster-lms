<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class GradeResult {

	public function __construct(
		public readonly AnswerVerdict $verdict,
		public readonly ?float $points,
		public readonly float $max_points,
		public readonly array $gap_verdicts = array(),
		public readonly array $option_verdicts = array()
	) {}
}
