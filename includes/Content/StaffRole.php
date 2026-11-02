<?php

namespace RoosterLMS\Content;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum StaffRole: int {
	case INSTRUCTOR = 1;
	case ASSISTANT  = 2;
	case GRADER     = 3;
	case PRINCIPAL  = 4;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $role ) {
			if ( $role->slug() === $slug ) {
				return $role;
			}
		}
		return null;
	}

	public function is_instructor(): bool {
		return self::PRINCIPAL === $this || self::INSTRUCTOR === $this;
	}

	public static function assignable(): array {
		return array( self::INSTRUCTOR, self::ASSISTANT, self::GRADER );
	}

	public function label(): string {
		return match ( $this ) {
			self::PRINCIPAL => __( 'Principal instructor', 'rooster-lms' ),
			self::INSTRUCTOR => __( 'Instructor', 'rooster-lms' ),
			self::ASSISTANT => __( 'Assistant', 'rooster-lms' ),
			self::GRADER => __( 'Grader', 'rooster-lms' ),
		};
	}
}
