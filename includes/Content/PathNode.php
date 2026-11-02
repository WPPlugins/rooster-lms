<?php

namespace RoosterLMS\Content;

defined( 'ABSPATH' ) || exit;

final class PathNode {

	public function __construct(
		public readonly int $course_id,
		public readonly bool $hidden,
		public readonly PrereqRule $rule,
		public readonly int $min_percent,
		public readonly PathProgress $progress,
		public readonly int $percent,
		public readonly bool $met,
		public readonly ?PathLock $lock,
		public readonly PathAccess $access,
		public readonly array $requires,
		public readonly array $needed_for,
		public readonly int $level,
		public readonly bool $startable,
		public readonly bool $next,
		public readonly int $post_id,
		public readonly string $title,
		public readonly string $title_lang
	) {}
}
