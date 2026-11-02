<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class RegradeRow {

	public const CHANGED = 0;

	public const KEPT = 1;

	public function __construct(
		public readonly int $attempt_id,
		public readonly int $user_id,
		public readonly float $before_pct,
		public readonly float $after_pct,
		public readonly QuizResult $before_result,
		public readonly QuizResult $after_result,
		public readonly ?string $applied_at,
		public readonly int $kind = self::CHANGED,
		public readonly bool $completes = false,
		public readonly string $run = 'regrade',
		public readonly ?int $pass_percent = null
	) {}

	public static function from_row( array $r ): self {
		$run     = isset( $r['run_kind'] ) && str_starts_with( (string) $r['run_kind'], 'reeval' ) ? 'reevaluation' : 'regrade';
		$options = isset( $r['run_options'] ) && is_string( $r['run_options'] ) ? json_decode( $r['run_options'], true ) : null;
		$pass    = is_array( $options ) && isset( $options['rules']['pass_percent'] ) && is_numeric( $options['rules']['pass_percent'] ) ? (int) $options['rules']['pass_percent'] : null;
		return new self(
			(int) $r['attempt_id'],
			(int) $r['user_id'],
			(float) ( $r['before_pct'] ?? 0 ),
			(float) ( $r['after_pct'] ?? 0 ),
			QuizResult::tryFrom( (int) $r['before_result'] ) ?? QuizResult::NONE,
			QuizResult::tryFrom( (int) $r['after_result'] ) ?? QuizResult::NONE,
			isset( $r['applied_at'] ) ? (string) $r['applied_at'] : null,
			(int) ( $r['kind'] ?? self::CHANGED ),
			1 === (int) ( $r['completes'] ?? 0 ),
			$run,
			$pass
		);
	}

	public function to_array(): array {
		return array(
			'attempt_id'    => $this->attempt_id,
			'user_id'       => $this->user_id,
			'before_pct'    => $this->before_pct,
			'after_pct'     => $this->after_pct,
			'before_result' => $this->before_result->slug(),
			'after_result'  => $this->after_result->slug(),
			'applied_at'    => $this->applied_at,
			'kind'          => self::KEPT === $this->kind ? 'kept' : 'changed',
			'completes'     => $this->completes,
		);
	}
}
