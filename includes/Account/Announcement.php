<?php

namespace RoosterLMS\Account;

defined( 'ABSPATH' ) || exit;

final class Announcement {

	public const SCOPE_COURSE = 1;

	public const SCOPE_ORG = 2;

	public const PUBLISHED = 1;

	public const WITHDRAWN = 2;

	public function __construct(
		public readonly int $id,
		public readonly int $scope_type,
		public readonly int $scope_id,
		public readonly int $course_id,
		public readonly int $author_id,
		public readonly string $title,
		public readonly string $body,
		public readonly string $lang,
		public readonly int $status,
		public readonly bool $notify,
		public readonly string $published_at,
		public readonly string $updated_at,
		public readonly int $audience = 1,
		public readonly int $target_course_id = 0
	) {}

	public static function from_row( array $r ): self {
		return new self(
			(int) $r['id'],
			(int) $r['scope_type'],
			(int) $r['scope_id'],
			(int) $r['course_id'],
			(int) $r['author_id'],
			(string) $r['title'],
			(string) $r['body'],
			(string) $r['lang'],
			(int) $r['status'],
			! empty( $r['notify'] ),
			(string) $r['published_at'],
			(string) $r['updated_at'],
			(int) ( $r['audience'] ?? 1 ),
			(int) ( $r['target_course_id'] ?? 0 )
		);
	}

	public function to_array(): array {
		return array(
			'id'           => $this->id,
			'scope'        => self::SCOPE_COURSE === $this->scope_type ? 'course' : 'org',
			'scope_id'     => $this->scope_id,
			'course_id'    => $this->course_id,
			'author_id'    => $this->author_id,
			'title'        => $this->title,
			'body'         => $this->body,
			'lang'         => $this->lang,
			'status'       => self::PUBLISHED === $this->status ? 'published' : 'withdrawn',
			'notify'       => $this->notify,
			'published_at' => $this->published_at,
			'updated_at'   => $this->updated_at,
			'audience'     => AnnouncementAudience::EARLIER_LEARNERS->value === $this->audience ? 'earlier_learners' : 'scope',
		);
	}

	public static function allowed_html(): array {
		return array(
			'p'      => array(),
			'br'     => array(),
			'strong' => array(),
			'em'     => array(),
			'a'      => array(
				'href'   => true,
				'rel'    => true,
				'target' => true,
			),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
		);
	}
}
