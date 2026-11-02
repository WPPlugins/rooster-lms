<?php

namespace RoosterLMS\Invitations;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	public const LENGTH = 43;

	public static function issue(): string {
		return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url of random bytes (a token), not obfuscation.
	}

	public static function seed(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	public static function for_invitee( int $invitee_id, string $seed ): string {
		if ( $invitee_id <= 0 || 1 !== preg_match( '/^[0-9a-f]{32}$/', $seed ) ) {
			return '';
		}
		return rtrim( strtr( base64_encode( hash_hmac( 'sha256', 'rsvp-token|' . $invitee_id . '|' . $seed, wp_salt( 'auth' ), true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url of a MAC (a token), not obfuscation.
	}

	public static function well_formed( string $token ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{' . self::LENGTH . '}$/', $token );
	}

	public static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	public static function form_secret( string $token_hash ): string {
		return hash_hmac( 'sha256', 'rsvp-form|' . $token_hash, wp_salt( 'nonce' ) );
	}

	public static function secret_ok( string $token_hash, string $secret ): bool {
		return '' !== $token_hash && '' !== $secret && hash_equals( self::form_secret( $token_hash ), $secret );
	}

	public static function address( string $email ): string {
		$email = strtolower( trim( $email ) );
		return strlen( $email ) <= 100 && false !== is_email( $email ) ? $email : '';
	}

	public static function email_hash( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}
}
