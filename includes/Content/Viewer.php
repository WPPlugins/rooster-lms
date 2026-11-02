<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class Viewer {

	public function __construct(
		public readonly int $user_id,
		public readonly bool $course_staff,
		public readonly bool $lesson_staff,
		public readonly bool $quiz_staff,
		public readonly array $own_types,
		public readonly bool $guest_hidden,
		public readonly array $org_ids,
		public readonly bool $org_wide,
		public readonly string $now,
		public readonly bool $own_only = false,
		public readonly ?array $listed = null
	) {}

	public function listed_org_ids(): array {
		return $this->listed ?? $this->org_ids;
	}

	public function lists_public(): bool {
		return ! $this->guest_hidden && ! $this->own_only;
	}

	public function is_guest(): bool {
		return $this->user_id <= 0;
	}
}
