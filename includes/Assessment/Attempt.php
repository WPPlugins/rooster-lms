<?php

namespace RoosterLMS\Assessment;

defined( 'ABSPATH' ) || exit;

final class Attempt {

	public const DEVICE_UNKNOWN = 0;
	public const DEVICE_PHONE   = 1;
	public const DEVICE_TABLET  = 2;
	public const DEVICE_DESKTOP = 3;

	public const TZ_MAX = 840;

	public function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly int $item_id,
		public readonly int $unit_id,
		public readonly int $course_id,
		public readonly int $cycle,
		public readonly int $attempt_no,
		public readonly string $token,
		public readonly string $lang,
		public readonly AttemptStatus $status,
		public readonly string $started_at,
		public readonly ?string $submitted_at,
		public readonly ?float $points,
		public readonly ?float $max_points,
		public readonly ?float $score_pct,
		public readonly QuizResult $result,
		public readonly ?int $duration_sec,
		public readonly ?string $deadline_at,
		public readonly ?string $graded_at,
		public readonly ?int $pass_percent = null,
		public readonly QuizMode $mode = QuizMode::GRADED,
		public readonly int $org_id = 0,
		public readonly int $cohort_id = 0,
		public readonly Delivery $delivery = Delivery::ALL,
		public readonly Disclosure $disclosure = Disclosure::AFTER_ATTEMPT,
		public readonly int $time_factor = 100,
		public readonly int $current_seq = 0,
		public readonly ?string $release_at = null,
		public readonly ?string $released_at = null,
		public readonly int $device = self::DEVICE_UNKNOWN,
		public readonly int $tz_offset = 0
	) {}

	public static function visible_sql( string $alias = '' ): string {
		$a = '' === $alias ? '' : $alias . '.';
		return '(' . $a . 'release_at IS NULL OR ' . $a . 'released_at IS NOT NULL)';
	}

	public function withheld(): bool {
		return null !== $this->release_at && null === $this->released_at
			&& ( AttemptStatus::GRADED === $this->status || AttemptStatus::NEEDS_REVIEW === $this->status );
	}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['user_id'],
			(int) $r['item_id'],
			(int) $r['unit_id'],
			(int) $r['course_id'],
			(int) $r['cycle'],
			(int) $r['attempt_no'],
			(string) $r['token'],
			(string) $r['lang'],
			AttemptStatus::tryFrom( (int) $r['status'] ) ?? AttemptStatus::OPEN,
			(string) $r['started_at'],
			isset( $r['submitted_at'] ) ? (string) $r['submitted_at'] : null,
			isset( $r['points'] ) ? (float) $r['points'] : null,
			isset( $r['max_points'] ) ? (float) $r['max_points'] : null,
			isset( $r['score_pct'] ) ? (float) $r['score_pct'] : null,
			QuizResult::tryFrom( (int) $r['result'] ) ?? QuizResult::NONE,
			isset( $r['duration_sec'] ) ? (int) $r['duration_sec'] : null,
			isset( $r['deadline_at'] ) ? (string) $r['deadline_at'] : null,
			isset( $r['graded_at'] ) ? (string) $r['graded_at'] : null,
			isset( $r['pass_percent'] ) ? (int) $r['pass_percent'] : null,
			QuizMode::tryFrom( (int) ( $r['mode'] ?? 1 ) ) ?? QuizMode::GRADED,
			(int) ( $r['org_id'] ?? 0 ),
			(int) ( $r['cohort_id'] ?? 0 ),
			Delivery::tryFrom( (int) ( $r['delivery'] ?? 1 ) ) ?? Delivery::ALL,
			Disclosure::tryFrom( (int) ( $r['disclosure'] ?? 2 ) ) ?? Disclosure::AFTER_ATTEMPT,
			(int) ( $r['time_factor'] ?? 100 ),
			(int) ( $r['current_seq'] ?? 0 ),
			isset( $r['release_at'] ) ? (string) $r['release_at'] : null,
			isset( $r['released_at'] ) ? (string) $r['released_at'] : null,
			(int) ( $r['device'] ?? self::DEVICE_UNKNOWN ),
			(int) ( $r['tz_offset'] ?? 0 )
		);
	}

	public function to_array(): array {
		return array(
			'id'           => $this->id,
			'attempt_no'   => $this->attempt_no,
			'status'       => $this->status->slug(),
			'score_pct'    => $this->score_pct,
			'result'       => $this->result->slug(),
			'submitted_at' => $this->submitted_at,
			'deadline_at'  => $this->deadline_at,
			'mode'         => $this->mode->slug(),
			'pass_percent' => $this->pass_percent,
			'delivery'     => $this->delivery->slug(),
			'disclosure'   => $this->disclosure->slug(),
			'release_at'   => $this->release_at,
			'released_at'  => $this->released_at,
			'withheld'     => $this->withheld(),
		);
	}
}
