<?php

namespace RoosterLMS\Assessment\Reports;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ReportStatus: int {
	case OPEN     = 1;
	case ANSWERED = 2;
	case CLOSED   = 3;

	public function slug(): string {
		return match ( $this ) {
			self::OPEN => 'open',
			self::ANSWERED => 'answered',
			self::CLOSED => 'closed',
		};
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public function label(): string {
		return match ( $this ) {
			self::OPEN => _x( 'Open', 'problem report status', 'rooster-lms' ),
			self::ANSWERED => _x( 'Answered', 'problem report status', 'rooster-lms' ),
			self::CLOSED => _x( 'Closed', 'problem report status', 'rooster-lms' ),
		};
	}

	public function variant(): string {
		return match ( $this ) {
			self::OPEN => 'warning',
			self::ANSWERED => 'success',
			self::CLOSED => 'secondary',
		};
	}
}
