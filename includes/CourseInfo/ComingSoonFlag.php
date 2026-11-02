<?php

namespace RoosterLMS\CourseInfo;

defined( 'ABSPATH' ) || exit;

enum ComingSoonFlag: int {
	case ON           = 1;
	case SHOW_PRICE   = 2;
	case SHOW_DETAILS = 4;
	case PRE_ORDER    = 8;
	case NOTIFY       = 16;
	case COUNTDOWN    = 32;

	public function slug(): string {
		return match ( $this ) {
			self::ON => 'on',
			self::SHOW_PRICE => 'show_price',
			self::SHOW_DETAILS => 'show_details',
			self::PRE_ORDER => 'pre_order',
			self::NOTIFY => 'notify',
			self::COUNTDOWN => 'countdown',
		};
	}

	public static function slugs( int $mask ): array {
		$out = array();
		foreach ( self::cases() as $case ) {
			if ( 0 !== ( $mask & $case->value ) ) {
				$out[] = $case->slug();
			}
		}
		return $out;
	}

	public static function mask( array $slugs ): int {
		$mask = 0;
		foreach ( self::cases() as $case ) {
			if ( in_array( $case->slug(), $slugs, true ) ) {
				$mask |= $case->value;
			}
		}
		return $mask;
	}
}
