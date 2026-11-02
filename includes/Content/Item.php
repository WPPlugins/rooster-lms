<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Item {

	public function __construct(
		public readonly int $id,
		public readonly int $course_id,
		public readonly ?int $section_id,
		public readonly int $unit_id,
		public readonly int $position,
		public readonly bool $is_required,
		public readonly bool $is_preview,
		public readonly ItemState $state,
		public readonly ItemRules $rules = new ItemRules()
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['course_id'],
			null === $row['section_id'] ? null : (int) $row['section_id'],
			(int) $row['unit_id'],
			(int) $row['position'],
			(bool) (int) $row['is_required'],
			(bool) (int) $row['is_preview'],
			ItemState::tryFrom( (int) $row['state'] ) ?? ItemState::REMOVED,
			ItemRules::from_row( $row )
		);
	}
}
