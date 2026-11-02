<?php

namespace RoosterLMS\Import\Lms;

use RoosterLMS\Media\MediaSource;

defined( 'ABSPATH' ) || exit;

final class VideoSource {

	public static function parse( string $value ): ?array {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		if ( 1 === preg_match( '/^\[[a-z0-9_-]+[\s\]]/i', $value ) ) {
			return self::out( MediaSource::SHORTCODE, '', $value );
		}
		if ( 1 === preg_match( '/<iframe\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $value, $m ) ) {
			$known = self::url( html_entity_decode( $m[1], ENT_QUOTES ) );
			return null !== $known && MediaSource::EXTERNAL !== $known['source'] ? $known : self::out( MediaSource::EMBED, '', $value );
		}
		return self::url( $value );
	}

	private static function url( string $url ): ?array {
		$url = trim( $url );
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		if ( 1 !== preg_match( '#^https?://#i', $url ) || 1 === preg_match( '/\s/', $url ) ) {
			return null;
		}
		if ( 1 === preg_match( '#^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtube-nocookie\.com/embed/|youtu\.be/)([A-Za-z0-9_-]{6,})#i', $url, $m ) ) {
			return self::out( MediaSource::YOUTUBE, 'https://www.youtube.com/watch?v=' . $m[1], '', $m[1] );
		}
		if ( 1 === preg_match( '#^https?://(?:www\.)?(?:player\.)?vimeo\.com/(?:video/)?(\d+)#i', $url, $m ) ) {
			return self::out( MediaSource::VIMEO, 'https://vimeo.com/' . $m[1], '', $m[1] );
		}
		return self::out( MediaSource::EXTERNAL, $url, '' );
	}

	public static function duration( $value ): ?int {
		if ( is_int( $value ) || is_float( $value ) ) {
			return (int) $value > 0 ? (int) $value : null;
		}
		$value = strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) );
		if ( '' === $value ) {
			return null;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value > 0 ? (int) $value : null;
		}
		if ( 1 === preg_match( '/^(?:(\d+):)?(\d{1,2}):(\d{1,2})$/', $value, $m ) ) {
			$sec = (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];
			return $sec > 0 ? $sec : null;
		}
		if ( 1 === preg_match( '/^p(?:(\d+)d)?(?:t(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?)?$/', $value, $m ) ) {
			$sec = (int) ( $m[1] ?? 0 ) * 86400 + (int) ( $m[2] ?? 0 ) * 3600 + (int) ( $m[3] ?? 0 ) * 60 + (int) ( $m[4] ?? 0 );
			return $sec > 0 ? $sec : null;
		}
		if ( 1 === preg_match( '/^(\d+(?:\.\d+)?)\s*(second|sec|s|minute|min|m|hour|hr|h|day|d|week|wk|w)s?$/', $value, $m ) ) {
			$unit = array(
				's' => 1,
				'm' => 60,
				'h' => 3600,
				'd' => 86400,
				'w' => 604800,
			)[ $m[2][0] ];
			$sec  = (int) round( (float) $m[1] * $unit );
			return $sec > 0 ? $sec : null;
		}
		return null;
	}

	private static function out( MediaSource $source, string $url, string $embed, string $ref = '' ): array {
		return array(
			'source' => $source,
			'url'    => $url,
			'embed'  => $embed,
			'ref'    => $ref,
		);
	}
}
