<?php

namespace RoosterLMS\H5P;

defined( 'ABSPATH' ) || exit;

final class PlayerToken {

	public const TTL = 12 * HOUR_IN_SECONDS;

	private const KEYS = array( 'u', 'n', 'i', 'c', 'k', 'm' );

	public static function make( array $claims ): string {
		$payload = array();
		foreach ( self::KEYS as $key ) {
			$payload[ $key ] = 'm' === $key ? ( 'block' === ( $claims['m'] ?? '' ) ? 'block' : 'unit' ) : (int) ( $claims[ $key ] ?? 0 );
		}
		$payload['e'] = time() + self::TTL;
		$json         = (string) wp_json_encode( $payload );
		$body         = rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the token's own encoding, signed below.
		return $body . '.' . self::sign( $body );
	}

	public static function verify( string $token ): ?array {
		$parts = explode( '.', $token );
		if ( 2 !== count( $parts ) || '' === $parts[0] || ! hash_equals( self::sign( $parts[0] ), $parts[1] ) ) {
			return null;
		}
		$json = base64_decode( strtr( $parts[0], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the token's own encoding.
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) || (int) ( $data['e'] ?? 0 ) < time() ) {
			return null;
		}
		$out = array();
		foreach ( self::KEYS as $key ) {
			$out[ $key ] = 'm' === $key ? ( 'block' === ( $data['m'] ?? '' ) ? 'block' : 'unit' ) : (int) ( $data[ $key ] ?? 0 );
		}
		$out['e'] = (int) $data['e'];
		return $out;
	}

	private static function sign( string $body ): string {
		return hash_hmac( 'sha256', 'rooster-lms-h5p|' . $body, wp_salt( 'auth' ) );
	}
}
