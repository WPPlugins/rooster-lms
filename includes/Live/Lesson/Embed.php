<?php

namespace RoosterLMS\Live\Lesson;

use RoosterLMS\Live\Providers\LinkProvider;

defined( 'ABSPATH' ) || exit;

final class Embed {

	public const HOSTS = array( 'youtube.com', 'youtu.be', 'youtube-nocookie.com', 'vimeo.com', 'iframe.mediadelivery.net', 'cloudflarestream.com', 'videodelivery.net' );

	public static function clean( string $url ): string {
		$clean = LinkProvider::clean_url( trim( $url ) );
		if ( '' === $clean || ! self::allowed( (string) wp_parse_url( $clean, PHP_URL_HOST ) ) ) {
			return '';
		}
		return '' === self::src( $clean ) ? '' : $clean;
	}

	public static function src( string $url ): string {
		$url = LinkProvider::clean_url( $url );
		if ( '' === $url ) {
			return '';
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! self::allowed( $host ) ) {
			return '';
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$id   = '/^[A-Za-z0-9_-]{6,20}$/';
		if ( self::is( $host, 'youtube.com' ) || self::is( $host, 'youtu.be' ) || self::is( $host, 'youtube-nocookie.com' ) ) {
			$video = '';
			if ( self::is( $host, 'youtu.be' ) ) {
				$video = trim( $path, '/' );
			} elseif ( preg_match( '#^/(?:live|embed|shorts)/([^/]+)#', $path, $m ) ) {
				$video = $m[1];
			} else {
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$video = is_string( $query['v'] ?? null ) ? $query['v'] : '';
			}
			return 1 === preg_match( $id, $video ) ? 'https://www.youtube-nocookie.com/embed/' . $video : '';
		}
		if ( self::is( $host, 'vimeo.com' ) ) {
			if ( preg_match( '#^/event/(\d{1,20})#', $path, $m ) ) {
				return 'https://vimeo.com/event/' . $m[1] . '/embed';
			}
			if ( preg_match( '#^/(?:video/)?(\d{1,20})(?:/([0-9a-f]{6,20}))?/?$#', $path, $m ) ) {
				return 'https://player.vimeo.com/video/' . $m[1] . ( isset( $m[2] ) && '' !== $m[2] ? '?h=' . $m[2] : '' );
			}
			return '';
		}
		return $url;
	}

	public static function iframe( string $url, string $title ): string {
		$src = self::src( $url );
		if ( '' === $src ) {
			return '';
		}
		return '<div class="rooster-lms-live-lesson__player"><iframe src="' . esc_url( $src ) . '" title="' . esc_attr( $title ) . '" loading="lazy" referrerpolicy="strict-origin-when-cross-origin" allow="autoplay; fullscreen; picture-in-picture; encrypted-media" allowfullscreen></iframe></div>';
	}

	public static function hosts(): array {
		$hosts = apply_filters( 'rooster_lms_live_stream_hosts', self::HOSTS );
		return array_values( array_filter( array_map( static fn( $h ): string => strtolower( trim( (string) $h ) ), is_array( $hosts ) ? $hosts : array() ) ) );
	}

	private static function allowed( string $host ): bool {
		$host = strtolower( $host );
		foreach ( self::hosts() as $allowed ) {
			if ( self::is( $host, $allowed ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is( string $host, string $domain ): bool {
		return $host === $domain || str_ends_with( $host, '.' . $domain );
	}
}
