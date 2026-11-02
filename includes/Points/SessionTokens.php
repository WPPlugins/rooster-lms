<?php

namespace RoosterLMS\Points;

defined( 'ABSPATH' ) || exit;

final class SessionTokens extends \WP_User_Meta_Session_Tokens {

	public static function for_user( int $user_id ): self {
		return new self( $user_id );
	}

	public function keep_newest( int $limit, string $keep_verifier ): int {
		$sessions = array_filter( $this->get_sessions(), fn( $session ): bool => $this->is_still_valid( $session ) );
		if ( count( $sessions ) <= $limit ) {
			return 0;
		}
		uksort(
			$sessions,
			static function ( $a, $b ) use ( $sessions, $keep_verifier ): int {
				if ( $a === $keep_verifier ) {
					return -1;
				}
				if ( $b === $keep_verifier ) {
					return 1;
				}
				return (int) ( $sessions[ $b ]['login'] ?? 0 ) <=> (int) ( $sessions[ $a ]['login'] ?? 0 );
			}
		);
		$kept = array_slice( $sessions, 0, $limit, true );
		$this->update_sessions( $kept );
		return count( $sessions ) - count( $kept );
	}
}
