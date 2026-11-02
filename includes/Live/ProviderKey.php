<?php

namespace RoosterLMS\Live;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ProviderKey: int {
	case LINK  = 1;
	case ZOOM  = 2;
	case EROOM = 3;
	case IN_PERSON = 4;
	case STREAM    = 5;
	case MEET  = 6;
	case TEAMS = 7;

	public function slug(): string {
		return match ( $this ) {
			self::LINK => 'link',
			self::ZOOM => 'zoom',
			self::EROOM => 'eroom',
			self::IN_PERSON => 'in_person',
			self::STREAM => 'stream',
			self::MEET => 'meet',
			self::TEAMS => 'teams',
		};
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}
}
