<?php

namespace RoosterLMS\Certificates;

defined( 'ABSPATH' ) || exit;

final class CertificateCode {

	public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	public const LENGTH = 16;

	public static function generate(): string {
		$bytes = random_bytes( 10 );
		$bits  = '';
		foreach ( str_split( $bytes ) as $byte ) {
			$bits .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}
		$code = '';
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$code .= self::ALPHABET[ bindec( $chunk ) ];
		}
		return $code;
	}

	public static function normalise( string $raw ): ?string {
		$code = strtoupper( (string) preg_replace( '/[\s\-]+/u', '', $raw ) );
		$code = strtr(
			$code,
			array(
				'O' => '0',
				'I' => '1',
				'L' => '1',
			)
		);
		if ( self::LENGTH !== strlen( $code ) || strspn( $code, self::ALPHABET ) !== self::LENGTH ) {
			return null;
		}
		return $code;
	}

	public static function legacy( string $raw ): ?string {
		$code = trim( $raw );
		return 1 === preg_match( '/^[A-Za-z0-9_-]{4,32}$/', $code ) ? $code : null;
	}

	public static function lookup( string $raw ): ?string {
		return self::normalise( $raw ) ?? self::legacy( $raw );
	}

	public static function display( string $code ): string {
		if ( self::LENGTH !== strlen( $code ) || strspn( $code, self::ALPHABET ) !== self::LENGTH ) {
			return $code;
		}
		return implode( '-', str_split( $code, 4 ) );
	}
}
