<?php

namespace RoosterLMS\Faq;

defined( 'ABSPATH' ) || exit;

final class Faq {

	public const PUBLISHED = 1;

	public const DRAFT = 2;

	public const ARCHIVED = 3;

	public function __construct(
		public readonly int $id,
		public readonly int $group_id,
		public readonly string $question,
		public readonly string $answer,
		public readonly int $position,
		public readonly int $state,
		public readonly int $created_by,
		public readonly string $created_at,
		public readonly string $updated_at
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['group_id'],
			(string) $r['question'],
			(string) $r['answer'],
			(int) $r['position'],
			(int) $r['state'],
			(int) $r['created_by'],
			(string) $r['created_at'],
			(string) $r['updated_at']
		);
	}

	public static function state_slug( int $state ): string {
		return match ( $state ) {
			self::DRAFT => 'draft',
			self::ARCHIVED => 'archived',
			default => 'published',
		};
	}

	public static function state_of( string $slug ): ?int {
		return match ( $slug ) {
			'published' => self::PUBLISHED,
			'draft' => self::DRAFT,
			'archived' => self::ARCHIVED,
			default => null,
		};
	}
}
