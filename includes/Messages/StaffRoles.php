<?php

namespace RoosterLMS\Messages;

defined( 'ABSPATH' ) || exit;

final class StaffRoles {

	public const TRAINERS = 1;

	public const MANAGERS = 2;

	public const ADMINS = 4;

	public const UNIT_MANAGERS = 8;

	public const REVIEWERS = 16;

	public const ALL = 31;

	public const DEFAULT_CHOICES = array( 'trainers', 'managers', 'unit_managers', 'admins' );

	public static function bits(): array {
		return array(
			'trainers'      => self::TRAINERS,
			'managers'      => self::MANAGERS,
			'unit_managers' => self::UNIT_MANAGERS,
			'reviewers'     => self::REVIEWERS,
			'admins'        => self::ADMINS,
		);
	}

	public static function slugs( int $mask ): array {
		$out = array();
		foreach ( self::bits() as $slug => $bit ) {
			if ( $mask & $bit ) {
				$out[] = $slug;
			}
		}
		return $out;
	}

	public static function mask( array $slugs ): int {
		$mask = 0;
		foreach ( $slugs as $slug ) {
			$mask |= self::bits()[ (string) $slug ] ?? 0;
		}
		return $mask;
	}

	public static function labels(): array {
		return array(
			'trainers'      => __( 'Trainers of the course', 'rooster-lms' ),
			'managers'      => __( 'Managers of the organisation concerned (never another organisation\'s)', 'rooster-lms' ),
			'unit_managers' => __( 'Managers of the part of the organisation concerned, and of the parts above it', 'rooster-lms' ),
			'reviewers'     => __( 'Reviewers of the admissions flow (its tutors and the managers who may review it)', 'rooster-lms' ),
			'admins'        => __( 'Site administrators', 'rooster-lms' ),
		);
	}

	public static function choices( string $key ): array {
		$entry  = Template::CUSTOM === $key ? null : Catalog::entry( $key );
		$wanted = is_array( $entry['staff_choices'] ?? null ) && array() !== $entry['staff_choices'] ? array_map( 'strval', $entry['staff_choices'] ) : self::DEFAULT_CHOICES;
		return array_values( array_intersect( array_keys( self::bits() ), $wanted ) );
	}

	public static function allowed( string $key ): int {
		return self::mask( self::choices( $key ) );
	}
}
