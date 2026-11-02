<?php

namespace RoosterLMS\Consent;

// phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- $this inside enum methods (PHP 8.1).

defined( 'ABSPATH' ) || exit;

enum ServiceNotice: int {
	case REMINDERS  = 1;
	case CHANGES    = 2;
	case RECORDINGS = 4;

	public function slug(): string {
		return strtolower( $this->name );
	}

	public static function from_slug( string $slug ): ?self {
		foreach ( self::cases() as $case ) {
			if ( $case->slug() === $slug ) {
				return $case;
			}
		}
		return null;
	}

	public static function for_key( string $notif_key ): ?self {
		return match ( $notif_key ) {
			'live_reminder_24h', 'live_reminder_1h' => self::REMINDERS,
			'live_changed', 'live_cancelled' => self::CHANGES,
			'recording_available' => self::RECORDINGS,
			default => null,
		};
	}
}
