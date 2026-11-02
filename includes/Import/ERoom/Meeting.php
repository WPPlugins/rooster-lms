<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Live\ERoom\ERoom;

defined( 'ABSPATH' ) || exit;

final class Meeting {

	public function __construct(
		public readonly int $post_id,
		public readonly string $post_type,
		public readonly string $status,
		public readonly string $title,
		public readonly string $service,
		public readonly string $timezone,
		public readonly ?string $starts_local,
		public readonly ?string $starts_at,
		public readonly int $duration_min,
		public readonly string $rrule,
		public readonly string $password,
		public readonly string $meeting_id,
		public readonly string $join_url,
		public readonly string $start_url,
		public readonly array $occurrences,
		public readonly array $options,
		public readonly string $host,
		public readonly string $meet_id = '',
		public readonly string $meet_link = '',
		public readonly string $teams_id = '',
		public readonly string $teams_link = '',
		public readonly string $agenda = ''
	) {}

	public function is_scheduled(): bool {
		return null !== $this->starts_local;
	}

	public function is_webinar(): bool {
		return ERoom::WEBINAR === $this->post_type;
	}
}
