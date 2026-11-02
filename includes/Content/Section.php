<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Section {

	public function __construct(
		public readonly int $id,
		public readonly int $course_id,
		public readonly int $position,
		public readonly string $title
	) {}

	public static function from_row( array $row ): self {
		return new self( (int) $row['id'], (int) $row['course_id'], (int) $row['position'], (string) $row['title'] );
	}
}
