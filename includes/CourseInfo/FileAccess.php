<?php

namespace RoosterLMS\CourseInfo;

defined( 'ABSPATH' ) || exit;

enum FileAccess: int {
	case ENROLLED = 1;
	case EVERYONE = 2;

	public function slug(): string {
		return self::ENROLLED === $this ? 'enrolled' : 'everyone';
	}

	public static function from_slug( string $slug ): ?self {
		return match ( $slug ) {
			'enrolled' => self::ENROLLED,
			'everyone' => self::EVERYONE,
			default => null,
		};
	}
}
