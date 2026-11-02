<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class QuizView {

	public function __construct( public readonly int $unit_id, public readonly array $questions, public readonly float $max_points, public readonly string $mode = 'graded', public readonly ?int $pass_percent = null ) {}

	public function question( string $uuid ): ?QuestionView {
		foreach ( $this->questions as $q ) {
			if ( $q->uuid === $uuid ) {
				return $q;
			}
		}
		return null;
	}

	public function to_array(): array {
		return array(
			'unit_id'      => $this->unit_id,
			'max_points'   => $this->max_points,
			'mode'         => $this->mode,
			'pass_percent' => $this->pass_percent,
			'questions'    => array_map( static fn( QuestionView $q ): array => $q->to_array(), $this->questions ),
		);
	}
}
