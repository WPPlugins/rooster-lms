<?php

namespace RoosterLMS\Live;

defined( 'ABSPATH' ) || exit;

final class Crypto {

	public const PREFIX = 'rl1:';

	public static function seal( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . self::encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	public static function open( string $sealed ): string {
		if ( ! self::is_sealed( $sealed ) ) {
			return '';
		}
		$bytes = self::decode( substr( $sealed, strlen( self::PREFIX ) ) );
		if ( strlen( $bytes ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		} catch ( \SodiumException $e ) {
			return '';
		}
		return false === $plain ? '' : $plain;
	}

	public static function is_sealed( string $value ): bool {
		return str_starts_with( $value, self::PREFIX ) && strlen( $value ) > strlen( self::PREFIX );
	}

	private static function key(): string {
		return sodium_crypto_generichash( 'rooster_lms_live|' . wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	private static function encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the transport of an encrypted value, not obfuscation.
	}

	private static function decode( string $text ): string {
		$decoded = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the transport of an encrypted value, not obfuscation.
		return false === $decoded ? '' : $decoded;
	}
}
