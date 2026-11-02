<?php

namespace RoosterLMS\Media;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum MediaSource: int {
	case FILE      = 1;
	case YOUTUBE   = 2;
	case VIMEO     = 3;
	case EXTERNAL  = 4;
	case EMBED     = 5;
	case SHORTCODE = 6;
	case PRESTO    = 7;
	case VDOCIPHER = 8;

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
