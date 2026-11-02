<?php

namespace RoosterLMS\Invitations;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AnswerSource: int {
	case LINK    = 1;
	case ACCOUNT = 2;
	case ADMIN   = 3;
	case IMPORT  = 4;

	public function label(): string {
		return match ( $this ) {
			self::LINK => __( 'E-mail link', 'rooster-lms' ),
			self::ACCOUNT => __( 'Account', 'rooster-lms' ),
			self::ADMIN => __( 'Set by staff', 'rooster-lms' ),
			self::IMPORT => __( 'Import', 'rooster-lms' ),
		};
	}
}
