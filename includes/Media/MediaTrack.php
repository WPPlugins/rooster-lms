<?php

namespace RoosterLMS\Media;

defined( 'ABSPATH' ) || exit;

final class MediaTrack {

	public function __construct(
		public readonly int $id,
		public readonly int $media_id,
		public readonly int $attachment_id,
		public readonly string $lang,
		public readonly TrackKind $kind,
		public readonly string $label,
		public readonly int $sort
	) {}

	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(int) $row['media_id'],
			(int) $row['attachment_id'],
			(string) $row['lang'],
			TrackKind::tryFrom( (int) $row['kind'] ) ?? TrackKind::CAPTIONS,
			(string) $row['label'],
			(int) $row['sort']
		);
	}
}
