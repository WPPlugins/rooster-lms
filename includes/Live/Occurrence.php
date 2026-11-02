<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Occurrence {

	public const SCHEDULED = 1;

	public const CANCELLED = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $session_id,
		public readonly string $starts_at,
		public readonly string $ends_at,
		public readonly string $provider_ref,
		public readonly int $state,
		public readonly Phase $phase = Phase::SCHEDULED,
		public readonly int $phase_by = 0,
		public readonly RecordingKind $recording_kind = RecordingKind::NONE,
		public readonly int $recording_unit_id = 0,
		public readonly string $recording_url_sealed = '',
		public readonly string $recording_file = '',
		public readonly string $recording_mime = '',
		public readonly int $recording_size = 0,
		public readonly string $note = ''
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['session_id'],
			(string) $r['starts_at'],
			(string) $r['ends_at'],
			(string) $r['provider_ref'],
			(int) $r['state'],
			Phase::tryFrom( (int) ( $r['phase'] ?? 1 ) ) ?? Phase::SCHEDULED,
			(int) ( $r['phase_by'] ?? 0 ),
			RecordingKind::tryFrom( (int) ( $r['recording_kind'] ?? 0 ) ) ?? RecordingKind::NONE,
			(int) ( $r['recording_unit_id'] ?? 0 ),
			(string) ( $r['recording_url'] ?? '' ),
			(string) ( $r['recording_file'] ?? '' ),
			(string) ( $r['recording_mime'] ?? '' ),
			(int) ( $r['recording_size'] ?? 0 ),
			(string) ( $r['note'] ?? '' )
		);
	}

	public function start(): \DateTimeImmutable {
		return new \DateTimeImmutable( $this->starts_at, new \DateTimeZone( 'UTC' ) );
	}

	public function end(): \DateTimeImmutable {
		return new \DateTimeImmutable( $this->ends_at, new \DateTimeZone( 'UTC' ) );
	}

	public function is_cancelled(): bool {
		return self::CANCELLED === $this->state;
	}

	public function live_state( int $join_before_min, \DateTimeImmutable $now ): LiveState {
		return Schedule::state( $this->start(), $this->end(), $join_before_min, $now );
	}
}
