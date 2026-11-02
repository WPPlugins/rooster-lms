<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;
use RoosterLMS\Live\Crypto;
use RoosterLMS\Live\ProviderKey;
use RoosterLMS\Live\Session;

defined( 'ABSPATH' ) || exit;

final class LinkProvider implements Provider {

	public const MAX_LENGTH = 2000;

	public function key(): string {
		return ProviderKey::LINK->slug();
	}

	public function label(): string {
		return __( 'Meeting link', 'rooster-lms' );
	}

	public function available(): bool {
		return true;
	}

	public function supports( string $feature ): bool {
		return self::RECURRENCE === $feature;
	}

	public function save( Session $s, array $input ): ProviderResult {
		if ( array_key_exists( 'join_url', $input ) ) {
			$raw = is_string( $input['join_url'] ) ? trim( $input['join_url'] ) : '';
			if ( '' === $raw ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'field'  => 'join_url',
						'reason' => 'required',
					)
				);
			}
			$join = self::clean_url( $raw );
		} else {
			$join = $s->join_url;
		}
		if ( '' === $join ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'field'  => 'join_url',
					'reason' => array_key_exists( 'join_url', $input ) ? 'https' : 'required',
				)
			);
		}
		if ( array_key_exists( 'host_url', $input ) ) {
			$raw  = is_string( $input['host_url'] ) ? trim( $input['host_url'] ) : '';
			$host = '' === $raw ? '' : self::clean_url( $raw );
			if ( '' !== $raw && '' === $host ) {
				DomainError::raise(
					ErrorCode::INVALID,
					array(
						'field'  => 'host_url',
						'reason' => 'https',
					)
				);
			}
		} else {
			$host = Crypto::open( $s->host_url_sealed );
		}
		return new ProviderResult( '', $join, $host );
	}

	public function delete( Session $s ): void {}

	public function join_url( Session $s, int $user_id ): string {
		return $s->join_url;
	}

	public function host_url( Session $s ): string {
		$host = Crypto::open( $s->host_url_sealed );
		return '' === $host ? $s->join_url : $host;
	}

	public static function clean_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > self::MAX_LENGTH || preg_match( '/[\s\x00-\x1f\x7f]/', $url ) ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/', $host ) ) {
			return '';
		}
		$clean = esc_url_raw( $url, array( 'https' ) );
		return $clean === $url ? $clean : '';
	}
}
