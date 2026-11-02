<?php

namespace RoosterLMS\Persons;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum VocabState: int {
	case ACTIVE   = 1;
	case ARCHIVED = 2;

	public function slug(): string {
		return self::ACTIVE === $this ? 'active' : 'archived';
	}

	public static function from_slug( string $slug ): ?self {
		return match ( $slug ) {
			'active' => self::ACTIVE,
			'archived' => self::ARCHIVED,
			default => null,
		};
	}
}
