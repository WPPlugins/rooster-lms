<?php

namespace RoosterLMS\Invitations;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum RsvpAnswer: int {
	case NONE  = 0;
	case YES   = 1;
	case NO    = 2;
	case MAYBE = 3;

	public function bit(): int {
		return match ( $this ) {
			self::YES => 1,
			self::NO => 2,
			self::MAYBE => 4,
			self::NONE => 0,
		};
	}

	public function slug(): string {
		return self::NONE === $this ? '' : strtolower( $this->name );
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( array( self::YES, self::NO, self::MAYBE ) as $answer ) {
			if ( $answer->slug() === $slug ) {
				return $answer;
			}
		}
		return null;
	}

	public static function offered( int $bits ): array {
		return array_values( array_filter( array( self::YES, self::NO, self::MAYBE ), static fn( self $a ): bool => 0 !== ( $bits & $a->bit() ) ) );
	}

	public function button(): string {
		return match ( $this ) {
			self::YES => __( 'Yes, I will be there', 'rooster-lms' ),
			self::NO => __( 'No, I cannot attend', 'rooster-lms' ),
			self::MAYBE => __( 'Maybe', 'rooster-lms' ),
			self::NONE => '',
		};
	}

	public function label(): string {
		return match ( $this ) {
			self::YES => __( 'Yes', 'rooster-lms' ),
			self::NO => __( 'No', 'rooster-lms' ),
			self::MAYBE => __( 'Maybe', 'rooster-lms' ),
			self::NONE => __( 'No answer', 'rooster-lms' ),
		};
	}
}
