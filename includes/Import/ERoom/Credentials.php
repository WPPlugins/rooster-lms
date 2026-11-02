<?php

namespace RoosterLMS\Import\ERoom;

use RoosterLMS\Live\ERoom\ERoom;
use RoosterLMS\Live\Providers\ZoomCredentials;

defined( 'ABSPATH' ) || exit;

final class Credentials {

	public const OPTIONS = array( ERoom::SETTINGS_OPTION, 'ms_zoom_settings' );

	public static function found(): ?array {
		foreach ( self::OPTIONS as $option ) {
			$raw = get_option( $option, array() );
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$out = array(
				'account_id'    => self::text( $raw['auth_account_id'] ?? '' ),
				'client_id'     => self::text( $raw['auth_client_id'] ?? '' ),
				'client_secret' => self::text( $raw['auth_client_secret'] ?? '' ),
				'option'        => $option,
			);
			if ( '' !== $out['account_id'] && '' !== $out['client_id'] && '' !== $out['client_secret'] ) {
				return $out;
			}
		}
		return null;
	}

	public static function masked(): ?array {
		$found = self::found();
		if ( null === $found ) {
			return null;
		}
		return array(
			'account_id'    => self::mask( $found['account_id'] ),
			'client_id'     => self::mask( $found['client_id'] ),
			'client_secret' => '••••••••',
			'option'        => $found['option'],
		);
	}

	public static function offered(): bool {
		return ! ZoomCredentials::ours()->complete() && null !== self::found();
	}

	public static function copy(): string {
		if ( ZoomCredentials::ours()->complete() ) {
			return 'exists';
		}
		$found = self::found();
		if ( null === $found ) {
			return 'none';
		}
		ZoomCredentials::save( $found['account_id'], $found['client_id'], $found['client_secret'] );
		return 'copied';
	}

	public static function mask( string $value ): string {
		$tail = strlen( $value ) > 8 ? substr( $value, -4 ) : '';
		return '••••' . $tail;
	}

	private static function text( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}
}
