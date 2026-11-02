<?php

namespace RoosterLMS\Live;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class ProviderErrors {

	public static function message( DomainError $e, string $fallback = '' ): string {
		$fallback = '' !== $fallback ? $fallback : $e->error->message();
		$message = apply_filters( 'rooster_lms_live_provider_error_message', $fallback, $e );
		$message = is_string( $message ) ? trim( wp_strip_all_tags( $message ) ) : '';
		return '' !== $message ? $message : $fallback;
	}

	public static function is_provider( DomainError $e ): bool {
		return ErrorCode::PROVIDER_FAILED === $e->error || is_string( $e->data['provider'] ?? null );
	}

	public static function help_url( DomainError $e ): string {
		$url = is_string( $e->data['help_url'] ?? null ) ? trim( $e->data['help_url'] ) : '';
		if ( '' === $url ) {
			return '';
		}
		$url = esc_url_raw( $url, array( 'https', 'http' ) );
		return '' !== $url && '' !== wp_validate_redirect( $url, '' ) ? $url : '';
	}
}
