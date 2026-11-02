<?php

namespace RoosterLMS\Live\Providers;

use RoosterLMS\Live\Crypto;

defined( 'ABSPATH' ) || exit;

final class ZoomCredentials {

	public const OPTION = 'rooster_lms_live_zoom';

	public const NONE = '';

	public const OURS = 'rooster';

	public function __construct(
		public readonly string $account_id,
		public readonly string $client_id,
		public readonly string $client_secret,
		public readonly string $source
	) {}

	public static function current(): self {
		$ours = self::ours();
		return $ours->complete() ? $ours : new self( '', '', '', self::NONE );
	}

	public static function ours(): self {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		return new self(
			self::text( $raw['account_id'] ?? '' ),
			self::text( $raw['client_id'] ?? '' ),
			Crypto::open( self::text( $raw['client_secret'] ?? '' ) ),
			self::OURS
		);
	}

	public static function save( string $account_id, string $client_id, string $client_secret ): void {
		$old    = get_option( self::OPTION, array() );
		$old    = is_array( $old ) ? $old : array();
		$sealed = '' === $client_secret ? self::text( $old['client_secret'] ?? '' ) : Crypto::seal( $client_secret );
		if ( '' === $account_id && '' === $client_id && '' === $client_secret ) {
			self::clear();
			return;
		}
		update_option(
			self::OPTION,
			array(
				'account_id'    => $account_id,
				'client_id'     => $client_id,
				'client_secret' => $sealed,
			),
			false
		);
		ZoomApi::forget_token();
	}

	public static function clear(): void {
		delete_option( self::OPTION );
		ZoomApi::forget_token();
	}

	public function complete(): bool {
		return '' !== $this->account_id && '' !== $this->client_id && '' !== $this->client_secret;
	}

	public function fingerprint(): string {
		return substr( hash( 'sha256', $this->account_id . '|' . $this->client_id ), 0, 16 );
	}

	private static function text( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}
}
