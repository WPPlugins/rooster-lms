<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Unit {

	public function __construct(
		public readonly int $id,
		public readonly UnitType $type,
		public readonly ?int $home_post_id,
		public readonly ObjectState $state,
		public readonly int $quiz_mode = 1,
		public readonly ?LessonKind $lesson_kind = null,
		public readonly ?int $duration_sec = null,
		public readonly string $duration_label = ''
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			UnitType::tryFrom( (int) $row['unit_type'] ) ?? UnitType::LESSON,
			null === $row['home_post_id'] ? null : (int) $row['home_post_id'],
			ObjectState::tryFrom( (int) $row['state'] ) ?? ObjectState::DRAFT,
			max( 1, (int) ( $row['quiz_mode'] ?? 1 ) ),
			array_key_exists( 'lesson_kind', $row ) && null !== $row['lesson_kind'] ? ( LessonKind::tryFrom( (int) $row['lesson_kind'] ) ?? LessonKind::TEXT ) : null,
			isset( $row['duration_sec'] ) ? (int) $row['duration_sec'] : null,
			(string) ( $row['duration_label'] ?? '' )
		);
	}

	public function is_active(): bool {
		return ObjectState::ACTIVE === $this->state;
	}
}
