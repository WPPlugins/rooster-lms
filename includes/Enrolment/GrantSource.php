<?php

namespace RoosterLMS\Enrolment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum GrantSource: int {
	case MANUAL    = 1;
	case MATRIX    = 2;
	case AUDIENCE  = 4;
	case IMPORT    = 8;
	case SELF      = 16;
	case PURCHASE  = 32;
	case BULK      = 64;
	case API       = 128;
	case BRIDGE    = 256;
	case STAFF     = 512;
	case ADMISSION = 1024;
	case SUBSCRIPTION = 2048;
	case PLAN         = 4096;
	case PLACEMENT = 8192;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public function label(): string {
		return match ( $this ) {
			self::MANUAL => __( 'Assigned', 'rooster-lms' ),
			self::MATRIX => __( 'Access matrix', 'rooster-lms' ),
			self::AUDIENCE => __( 'Audience', 'rooster-lms' ),
			self::IMPORT => __( 'Import', 'rooster-lms' ),
			self::SELF => __( 'Self-enrolment', 'rooster-lms' ),
			self::PURCHASE => __( 'Purchase', 'rooster-lms' ),
			self::BULK => __( 'Bulk enrolment', 'rooster-lms' ),
			self::API => __( 'API', 'rooster-lms' ),
			self::BRIDGE => __( 'Bridge', 'rooster-lms' ),
			self::STAFF => __( 'Staff access', 'rooster-lms' ),
			self::ADMISSION => __( 'Admission', 'rooster-lms' ),
			self::SUBSCRIPTION => __( 'Subscription', 'rooster-lms' ),
			self::PLAN => __( 'Plan', 'rooster-lms' ),
			self::PLACEMENT => __( 'Placement', 'rooster-lms' ),
		};
	}

	public static function labels( int $mask ): array {
		$out = array();
		foreach ( self::cases() as $case ) {
			if ( ( $mask & $case->value ) !== 0 ) {
				$out[] = $case->label();
			}
		}
		return $out;
	}

	public static function counts( int $mask ): bool {
		return 0 === $mask || 0 !== ( $mask & ~self::STAFF->value );
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public static function slugs( int $mask ): array {
		$out = array();
		foreach ( self::cases() as $case ) {
			if ( ( $mask & $case->value ) !== 0 ) {
				$out[] = $case->slug();
			}
		}
		return $out;
	}
}
