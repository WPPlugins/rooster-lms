<?php

namespace RoosterLMS\Assessment;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum SealedProgress: int {
	case CONTINUE  = 1;
	case WAIT      = 2;
	case IF_PASSED = 3;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $s ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $s ) {
				return $case;
			}
		}
		return null;
	}

	public function may_continue( QuizResult $result ): bool {
		return match ( $this ) {
			self::CONTINUE => true,
			self::WAIT => false,
			self::IF_PASSED => QuizResult::PASSED === $result,
		};
	}
}
