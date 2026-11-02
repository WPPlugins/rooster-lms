<?php

namespace RoosterLMS\Media;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum TrackKind: int {
	case CAPTIONS  = 1;
	case SUBTITLES = 2;
	case CHAPTERS  = 3;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public static function slugs(): array {
		return array_map( static fn( self $c ): string => $c->slug(), self::cases() );
	}
}
