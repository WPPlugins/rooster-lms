<?php

namespace RoosterLMS\Persons;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum PersonTarget: int {
	case COURSE    = 1;
	case LESSON    = 2;
	case CATEGORY  = 3;
	case COMMITTEE = 4;
	case ORG       = 5;
	case ORG_UNIT  = 6;

	public const SITE_OWNER = 0;

	public function slug(): string {
		return match ( $this ) {
			self::COURSE => 'course',
			self::LESSON => 'lesson',
			self::CATEGORY => 'category',
			self::COMMITTEE => 'committee',
			self::ORG => 'org',
			self::ORG_UNIT => 'org_unit',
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

	public static function owners(): array {
		return array( self::ORG, self::ORG_UNIT, self::COURSE, self::CATEGORY );
	}

	public function can_own(): bool {
		return in_array( $this, self::owners(), true );
	}

	public function label(): string {
		return match ( $this ) {
			self::COURSE => __( 'Course', 'rooster-lms' ),
			self::LESSON => __( 'Lesson', 'rooster-lms' ),
			self::CATEGORY => __( 'Category', 'rooster-lms' ),
			self::COMMITTEE => _x( 'Committee', 'persons', 'rooster-lms' ),
			self::ORG => __( 'Organisation', 'rooster-lms' ),
			self::ORG_UNIT => __( 'Unit', 'rooster-lms' ),
		};
	}
}
