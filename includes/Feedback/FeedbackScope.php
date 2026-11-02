<?php

namespace RoosterLMS\Feedback;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum FeedbackScope: int {
	case CHAPTER      = 1;
	case COURSE_END   = 2;
	case MODULE_END   = 4;
	case CATEGORY_END = 8;

	public const ALL = 3;

	public const CATEGORY_POINTS = 12;

	public const EVERY = 15;

	public const QUIZ_END = 16;

	public const QUIZ_END_SLUG = 'quiz_end';

	public function slug(): string {
		return match ( $this ) {
			self::CHAPTER => 'chapter',
			self::COURSE_END => 'course_end',
			self::MODULE_END => 'module_end',
			self::CATEGORY_END => 'category_end',
		};
	}

	public function label(): string {
		return match ( $this ) {
			self::CHAPTER => __( 'End of each chapter', 'rooster-lms' ),
			self::COURSE_END => __( 'End of the course', 'rooster-lms' ),
			self::MODULE_END => __( 'End of each subcategory (a module): once all its courses are completed', 'rooster-lms' ),
			self::CATEGORY_END => __( 'End of the whole category (the programme): once all its courses are completed', 'rooster-lms' ),
		};
	}

	public function of_category(): bool {
		return self::MODULE_END === $this || self::CATEGORY_END === $this;
	}

	public function in( int $bits ): bool {
		return ( $bits & $this->value ) !== 0;
	}

	public static function bits_of( array $slugs ): int {
		$bits = 0;
		foreach ( self::cases() as $scope ) {
			if ( in_array( $scope->slug(), $slugs, true ) ) {
				$bits |= $scope->value;
			}
		}
		return $bits;
	}

	public static function slugs_of( int $bits ): array {
		$out = array();
		foreach ( self::cases() as $scope ) {
			if ( $scope->in( $bits ) ) {
				$out[] = $scope->slug();
			}
		}
		if ( 0 !== ( $bits & self::QUIZ_END ) ) {
			$out[] = self::QUIZ_END_SLUG;
		}
		return $out;
	}

	public static function where( int $bits ): string {
		$labels = array();
		foreach ( self::cases() as $scope ) {
			if ( $scope->in( $bits ) ) {
				$labels[] = $scope->label();
			}
		}
		if ( 0 !== ( $bits & self::QUIZ_END ) ) {
			$labels[] = self::quiz_end_label();
		}
		return implode( ', ', $labels );
	}

	public static function quiz_end_label(): string {
		return __( 'End of a quiz (the learners\' self-assessment)', 'rooster-lms' );
	}
}
