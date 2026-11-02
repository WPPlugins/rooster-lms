<?php

namespace RoosterLMS\Faq;

defined( 'ABSPATH' ) || exit;

enum FaqTarget: int {
	case SITE     = 0;
	case COURSE   = 1;
	case LESSON   = 2;
	case CATEGORY = 3;
	case ORG      = 5;
	case ORG_UNIT = 6;
	case PLAN     = 7;

	public function slug(): string {
		return match ( $this ) {
			self::SITE => 'site',
			self::COURSE => 'course',
			self::LESSON => 'lesson',
			self::CATEGORY => 'category',
			self::ORG => 'org',
			self::ORG_UNIT => 'org_unit',
			self::PLAN => 'plan',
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

	public static function slugs(): array {
		return array_map( static fn( self $t ): string => $t->slug(), self::cases() );
	}
}
