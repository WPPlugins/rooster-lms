<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Core\Clock;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	public const VIEW_TTL = 6 * HOUR_IN_SECONDS;

	public const LEARNER = 'l';

	public const TRAINER = 't';

	public static function view( int $user_id, int $occurrence_id, string $role, int $ttl = self::VIEW_TTL ): string {
		$role    = self::TRAINER === $role ? self::TRAINER : self::LEARNER;
		$expires = Clock::timestamp() + max( 60, $ttl );
		$payload = $occurrence_id . '.' . $user_id . '.' . $role . '.' . $expires;
		return $payload . '.' . self::mac( 'view', $payload );
	}

	public static function check_view( string $token, int $user_id, int $occurrence_id ): string {
		if ( $user_id <= 0 || 1 !== preg_match( '/^(\d{1,20})\.(\d{1,20})\.([lt])\.(\d{1,12})\.([0-9a-f]{40})$/', $token, $m ) ) {
			return '';
		}
		$payload = $m[1] . '.' . $m[2] . '.' . $m[3] . '.' . $m[4];
		if ( ! hash_equals( self::mac( 'view', $payload ), $m[5] ) || (int) $m[1] !== $occurrence_id || (int) $m[2] !== $user_id || (int) $m[4] < Clock::timestamp() ) {
			return '';
		}
		return $m[3];
	}

	public static function join( int $user_id, int $session_id ): string {
		$payload = $session_id . '.' . $user_id;
		return $payload . '.' . self::mac( 'join', $payload );
	}

	public static function check_join( string $token ): ?array {
		if ( 1 !== preg_match( '/^(\d{1,20})\.(\d{1,20})\.([0-9a-f]{40})$/', $token, $m ) || ! hash_equals( self::mac( 'join', $m[1] . '.' . $m[2] ), $m[3] ) ) {
			return null;
		}
		return array(
			'session' => (int) $m[1],
			'user'    => (int) $m[2],
		);
	}

	private static function mac( string $purpose, string $payload ): string {
		return substr( hash_hmac( 'sha256', 'rooster-lms-live-' . $purpose . '|' . $payload, wp_salt( 'auth' ) ), 0, 40 );
	}
}
