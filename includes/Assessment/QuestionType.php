<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum QuestionType: int {
	case SINGLE     = 1;
	case MULTIPLE   = 2;
	case TRUE_FALSE = 3;
	case GAPS       = 4;
	case SHORT      = 5;
	case ORDER      = 6;
	case MATCH      = 7;
	case ESSAY      = 8;
	case RATING     = 9;
	case H5P        = 10;
	case HOTSPOT    = 11;
	case LABEL      = 12;
	case MARK       = 13;

	public static function from_slug( string $s ): ?self {
		foreach ( self::cases() as $type ) {
			if ( $type->slug() === $s ) {
				return $type;
			}
		}
		return null;
	}

	public function slug(): string {
		return match ( $this ) {
			self::SINGLE => 'single',
			self::MULTIPLE => 'multiple',
			self::TRUE_FALSE => 'truefalse',
			self::GAPS => 'gaps',
			self::SHORT => 'short',
			self::ORDER => 'order',
			self::MATCH => 'match',
			self::ESSAY => 'essay',
			self::RATING => 'rating',
			self::H5P => 'h5p',
			self::HOTSPOT => 'hotspot',
			self::LABEL => 'label',
			self::MARK => 'mark',
		};
	}

	public function is_manual(): bool {
		return self::ESSAY === $this;
	}

	public function is_gradable(): bool {
		return self::RATING !== $this;
	}

	public function is_timeable(): bool {
		return self::ESSAY !== $this && self::RATING !== $this;
	}

	public function survey_only(): bool {
		return self::RATING === $this;
	}

	public function uses_options(): bool {
		return in_array( $this, array( self::SINGLE, self::MULTIPLE, self::TRUE_FALSE, self::ORDER ), true );
	}

	public function partial_by_default(): bool {
		return self::GAPS === $this || self::MATCH === $this || self::H5P === $this || self::LABEL === $this;
	}

	public function is_client_scored(): bool {
		return self::H5P === $this;
	}

	public function is_zoned(): bool {
		return self::HOTSPOT === $this || self::LABEL === $this;
	}

	public function label(): string {
		return match ( $this ) {
			self::SINGLE => __( 'Single choice', 'rooster-lms' ),
			self::MULTIPLE => __( 'Multiple choice', 'rooster-lms' ),
			self::TRUE_FALSE => __( 'True or false', 'rooster-lms' ),
			self::GAPS => __( 'Fill the gaps', 'rooster-lms' ),
			self::SHORT => __( 'Short answer', 'rooster-lms' ),
			self::ORDER => __( 'Ordering', 'rooster-lms' ),
			self::MATCH => __( 'Matching', 'rooster-lms' ),
			self::ESSAY => __( 'Essay', 'rooster-lms' ),
			self::RATING => __( 'Rating', 'rooster-lms' ),
			self::H5P => __( 'Interactive (H5P)', 'rooster-lms' ),
			self::HOTSPOT => __( 'Hotspot', 'rooster-lms' ),
			self::LABEL => __( 'Label the image', 'rooster-lms' ),
			self::MARK => __( 'Mark the words', 'rooster-lms' ),
		};
	}
}
