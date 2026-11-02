<?php

namespace RoosterLMS\Content;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum LessonKind: int {
	case TEXT  = 1;
	case VIDEO = 2;
	case AUDIO = 3;
	case PDF   = 4;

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

	public function media_kind(): ?\RoosterLMS\Media\MediaKind {
		return match ( $this ) {
			self::VIDEO => \RoosterLMS\Media\MediaKind::VIDEO,
			self::AUDIO => \RoosterLMS\Media\MediaKind::AUDIO,
			self::PDF => \RoosterLMS\Media\MediaKind::PDF,
			self::TEXT => null,
		};
	}
}
