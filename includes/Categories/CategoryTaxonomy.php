<?php

namespace RoosterLMS\Categories;

use RoosterLMS\Content\ObjectType;
use RoosterLMS\Content\PostTypes;
use RoosterLMS\Content\Taxonomies;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum CategoryTaxonomy: int {
	case COURSE = 1;
	case LESSON = 2;

	public function taxonomy(): string {
		return self::COURSE === $this ? Taxonomies::COURSE_CATEGORY : Taxonomies::LESSON_CATEGORY;
	}

	public static function from_taxonomy( string $taxonomy ): ?self {
		return match ( $taxonomy ) {
			Taxonomies::COURSE_CATEGORY => self::COURSE,
			Taxonomies::LESSON_CATEGORY => self::LESSON,
			default => null,
		};
	}

	public function object_type(): ObjectType {
		return self::COURSE === $this ? ObjectType::COURSE : ObjectType::UNIT;
	}

	public static function for_object_type( ObjectType $type ): self {
		return ObjectType::COURSE === $type ? self::COURSE : self::LESSON;
	}

	public function post_types(): array {
		return self::COURSE === $this ? array( PostTypes::COURSE ) : array( PostTypes::LESSON );
	}

	public function slug(): string {
		return self::COURSE === $this ? 'course' : 'lesson';
	}

	public static function from_slug( string $slug ): ?self {
		return match ( $slug ) {
			'course' => self::COURSE,
			'lesson' => self::LESSON,
			default => null,
		};
	}

	public function lock_name(): string {
		return \RoosterLMS\Data\Lock::CATEGORY_TREE . $this->value;
	}
}
