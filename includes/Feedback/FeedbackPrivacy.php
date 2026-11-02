<?php

namespace RoosterLMS\Feedback;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum FeedbackPrivacy: int {
	case CONFIDENTIAL = 1;
	case ATTRIBUTED   = 2;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $s ): ?self {
		foreach ( self::cases() as $privacy ) {
			if ( $privacy->slug() === $s ) {
				return $privacy;
			}
		}
		return null;
	}

	public function label(): string {
		return self::CONFIDENTIAL === $this ? __( 'Confidential (combined results only)', 'rooster-lms' ) : __( 'Attributed (managers see who answered)', 'rooster-lms' );
	}
}
