<?php

namespace RoosterLMS\Reports\Export;

use RoosterLMS\Core\Clock;
use RoosterLMS\Reports\ReportQuery;

defined( 'ABSPATH' ) || exit;

final class ExportToken {

	public const TTL = 600;

	public static function issue( int $user_id, ReportQuery $q, ExportFormat $f ): string {
		$json  = (string) wp_json_encode(
			array(
				'u' => $user_id,
				'q' => $q->to_array(),
				'f' => $f->value,
				'e' => Clock::timestamp() + self::TTL,
			)
		);
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::encode( $nonce . sodium_crypto_secretbox( $json, $nonce, self::key() ) );
	}

	public static function issue_report( int $user_id, string $kind, array $query, ExportFormat $f ): string {
		$json  = (string) wp_json_encode(
			array(
				'u' => $user_id,
				'k' => $kind,
				'r' => $query,
				'f' => $f->value,
				'e' => Clock::timestamp() + self::TTL,
			)
		);
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::encode( $nonce . sodium_crypto_secretbox( $json, $nonce, self::key() ) );
	}

	public static function verify_report( string $token, int $user_id ): ?array {
		$data = self::open( $token, $user_id );
		if ( null === $data || ! is_string( $data['k'] ?? null ) || ! is_array( $data['r'] ?? null ) ) {
			return null;
		}
		$format = ExportFormat::tryFrom( (string) ( $data['f'] ?? '' ) );
		return null === $format ? null : array(
			'kind'    => $data['k'],
			'query'   => $data['r'],
			'format'  => $format,
			'expires' => (int) $data['e'],
		);
	}

	private static function open( string $token, int $user_id ): ?array {
		$bytes = self::decode( $token );
		if ( strlen( $bytes ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$json = sodium_crypto_secretbox_open( substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		} catch ( \SodiumException $e ) {
			return null;
		}
		if ( false === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || $user_id <= 0 || (int) ( $data['u'] ?? 0 ) !== $user_id || (int) ( $data['e'] ?? 0 ) < Clock::timestamp() ) {
			return null;
		}
		return $data;
	}

	public static function verify( string $token, int $user_id ): ?array {
		$bytes = self::decode( $token );
		if ( strlen( $bytes ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		try {
			$json = sodium_crypto_secretbox_open( substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		} catch ( \SodiumException $e ) {
			return null;
		}
		if ( false === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || $user_id <= 0 || (int) ( $data['u'] ?? 0 ) !== $user_id || (int) ( $data['e'] ?? 0 ) < Clock::timestamp() ) {
			return null;
		}
		$format = ExportFormat::tryFrom( (string) ( $data['f'] ?? '' ) );
		if ( null === $format || ! is_array( $data['q'] ?? null ) || isset( $data['k'] ) ) {
			return null;
		}
		return array(
			'query'   => ReportQuery::from_array( $data['q'] ),
			'format'  => $format,
			'expires' => (int) $data['e'],
		);
	}

	private static function key(): string {
		return hash_hmac( 'sha256', 'rooster_lms_export', wp_salt( 'auth' ), true );
	}

	private static function encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a URL-safe token, not obfuscation.
	}

	private static function decode( string $text ): string {
		$decoded = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a URL-safe token, not obfuscation.
		return false === $decoded ? '' : $decoded;
	}
}
