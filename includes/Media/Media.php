<?php

namespace RoosterLMS\Media;

defined( 'ABSPATH' ) || exit;

final class Media {

	public function __construct(
		public readonly int $id,
		public readonly MediaOwner $owner_type,
		public readonly int $owner_id,
		public readonly MediaRole $role,
		public readonly MediaKind $kind,
		public readonly MediaSource $source,
		public readonly ?int $attachment_id,
		public readonly string $url,
		public readonly string $embed,
		public readonly string $ref,
		public readonly ?int $poster_id,
		public readonly ?int $width,
		public readonly ?int $duration_sec,
		public readonly ?int $pages,
		public readonly ?int $required_percent,
		public readonly int $flags,
		public readonly string $updated_at
	) {}

	public const FLAG_DOWNLOAD = 1;

	public const FLAG_AUTOPLAY_NEXT = 2;

	public static function from_row( array $row ): self {
		$opt = static fn( $v ): ?int => null === $v ? null : (int) $v;
		return new self(
			(int) $row['id'],
			MediaOwner::tryFrom( (int) $row['owner_type'] ) ?? MediaOwner::UNIT,
			(int) $row['owner_id'],
			MediaRole::tryFrom( (int) $row['role'] ) ?? MediaRole::PRIMARY,
			MediaKind::tryFrom( (int) $row['kind'] ) ?? MediaKind::VIDEO,
			MediaSource::tryFrom( (int) $row['source'] ) ?? MediaSource::FILE,
			$opt( $row['attachment_id'] ?? null ),
			(string) ( $row['url'] ?? '' ),
			(string) ( $row['embed'] ?? '' ),
			(string) ( $row['ref'] ?? '' ),
			$opt( $row['poster_id'] ?? null ),
			$opt( $row['width'] ?? null ),
			$opt( $row['duration_sec'] ?? null ),
			$opt( $row['pages'] ?? null ),
			$opt( $row['required_percent'] ?? null ),
			(int) ( $row['flags'] ?? 0 ),
			(string) ( $row['updated_at'] ?? '' )
		);
	}

	public function completes(): bool {
		return null !== $this->required_percent && $this->required_percent > 0;
	}
}
