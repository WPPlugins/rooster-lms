<?php

namespace RoosterLMS\Account;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum AccountMode: string {
	case LEARNER = 'learner';
	case STAFF   = 'staff';

	public const COOKIE = 'rooster_lms_account_mode';

	public static function remembered(): ?self {
		$raw = isset( $_COOKIE[ self::COOKIE ] ) && is_scalar( $_COOKIE[ self::COOKIE ] ) ? sanitize_key( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) : '';
		return self::tryFrom( $raw );
	}

	public static function remember( AccountMode $mode ): void {
		$_COOKIE[ self::COOKIE ] = $mode->value;
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$mode->value,
			array(
				'expires'  => time() + YEAR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
	}

	public function label(): string {
		return match ( $this ) {
			self::LEARNER => __( 'Learner mode', 'rooster-lms' ),
			self::STAFF => __( 'Instructor mode', 'rooster-lms' ),
		};
	}
}
