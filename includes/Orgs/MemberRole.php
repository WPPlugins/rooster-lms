<?php

namespace RoosterLMS\Orgs;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum MemberRole: int {
	case LEARNER    = 1;
	case MANAGER    = 2;
	case INSTRUCTOR = 4;
	case REPORTER   = 8;

	public const ALL = 15;

	public static function mask( MemberRole ...$roles ): int {
		$mask = 0;
		foreach ( $roles as $role ) {
			$mask |= $role->value;
		}
		return $mask;
	}

	public static function values_with( int $bits ): array {
		$bits &= self::ALL;
		$out   = array();
		for ( $value = 1; $value <= self::ALL; $value++ ) {
			if ( ( $value & $bits ) !== 0 ) {
				$out[] = $value;
			}
		}
		return $out;
	}

	public static function values_sql( int $bits ): string {
		$values = self::values_with( $bits );
		return array() === $values ? '0' : implode( ',', $values );
	}

	public static function from_mask( int $mask ): array {
		$out = array();
		foreach ( self::cases() as $role ) {
			if ( ( $mask & $role->value ) !== 0 ) {
				$out[] = $role;
			}
		}
		return $out;
	}

	public static function mask_from_slugs( array $slugs ): int {
		$mask = 0;
		foreach ( $slugs as $slug ) {
			$found = null;
			foreach ( self::cases() as $role ) {
				if ( is_string( $slug ) && $role->slug() === $slug ) {
					$found = $role;
				}
			}
			if ( null === $found ) {
				return 0;
			}
			$mask |= $found->value;
		}
		return $mask;
	}

	public static function slugs( int $mask ): array {
		return array_map( static fn( MemberRole $role ): string => $role->slug(), self::from_mask( $mask ) );
	}

	public function slug(): string {
		return match ( $this ) {
			self::LEARNER => 'learner',
			self::MANAGER => 'manager',
			self::INSTRUCTOR => 'instructor',
			self::REPORTER => 'reporter',
		};
	}

	public function label(): string {
		return match ( $this ) {
			self::LEARNER => __( 'Learner', 'rooster-lms' ),
			self::MANAGER => __( 'Manager', 'rooster-lms' ),
			self::INSTRUCTOR => __( 'Instructor', 'rooster-lms' ),
			self::REPORTER => __( 'Reporter', 'rooster-lms' ),
		};
	}
}
