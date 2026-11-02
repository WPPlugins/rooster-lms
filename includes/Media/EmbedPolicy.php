<?php

namespace RoosterLMS\Media;

defined( 'ABSPATH' ) || exit;

final class EmbedPolicy {

	public const MAX_EMBED = 20000;

	public const HOSTS = array(
		'youtube.com',
		'youtube-nocookie.com',
		'player.vimeo.com',
		'vimeo.com',
		'dailymotion.com',
		'loom.com',
		'fast.wistia.net',
		'wistia.com',
		'player.vdocipher.com',
		'iframe.mediadelivery.net',
		'w.soundcloud.com',
		'open.spotify.com',
		'web.microsoftstream.com',
		'kaltura.com',
		'player.twitch.tv',
		'ted.com',
	);

	public const ALLOW_TOKENS = array( 'autoplay', 'fullscreen', 'picture-in-picture', 'encrypted-media', 'clipboard-write', 'accelerometer', 'gyroscope', 'web-share' );

	public const SANDBOX = 'allow-scripts allow-same-origin allow-presentation allow-popups';

	private const IFRAME_ATTRS = array( 'width', 'height', 'title', 'allowfullscreen', 'frameborder', 'loading', 'referrerpolicy', 'style' );

	public static function hosts(): array {
		$hosts = apply_filters( 'rooster_lms_media_embed_hosts', self::HOSTS );
		$out   = array();
		foreach ( is_array( $hosts ) ? $hosts : self::HOSTS as $host ) {
			if ( is_string( $host ) && '' !== trim( $host ) ) {
				$out[] = strtolower( trim( $host ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function allowed_src( string $url ): bool {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || '' === (string) ( $parts['host'] ?? '' ) ) {
			return false;
		}
		return self::host_listed( strtolower( (string) $parts['host'] ), self::hosts() );
	}

	public static function host_listed( string $host, array $hosts ): bool {
		foreach ( $hosts as $allowed ) {
			if ( $host === $allowed || str_ends_with( $host, '.' . $allowed ) ) {
				return true;
			}
		}
		return false;
	}

	public static function iframes( string $html ): string {
		$allowed = array(
			'iframe' => array(
				'src'             => true,
				'width'           => true,
				'height'          => true,
				'title'           => true,
				'allow'           => true,
				'allowfullscreen' => true,
				'frameborder'     => true,
				'loading'         => true,
				'referrerpolicy'  => true,
				'style'           => true,
			),
		);
		$clean   = wp_kses( $html, $allowed, array( 'https' ) );
		if ( ! preg_match_all( '/<iframe\b[^>]*>\s*<\/iframe>|<iframe\b[^>]*\/?>/i', $clean, $m ) ) {
			return '';
		}
		$out = array();
		foreach ( $m[0] as $tag ) {
			$frame = self::rebuild( $tag );
			if ( '' !== $frame ) {
				$out[] = $frame;
			}
		}
		return implode( "\n", $out );
	}

	private static function rebuild( string $tag ): string {
		$inner = (string) preg_replace( '#^<iframe\b|/?>(\s*</iframe>)?$#i', '', trim( $tag ) );
		$attrs = array();
		foreach ( wp_kses_hair( $inner, array( 'https' ) ) as $name => $attr ) {
			$attrs[ strtolower( (string) $name ) ] = $attr;
		}
		$src = html_entity_decode( (string) ( $attrs['src']['value'] ?? '' ), ENT_QUOTES );
		if ( ! self::allowed_src( $src ) ) {
			return '';
		}
		$html = '<iframe src="' . esc_url( $src, array( 'https' ) ) . '"';
		foreach ( self::IFRAME_ATTRS as $name ) {
			if ( ! isset( $attrs[ $name ] ) ) {
				continue;
			}
			$html .= 'y' === ( $attrs[ $name ]['vless'] ?? 'n' ) ? ' ' . $name : ' ' . $name . '="' . esc_attr( html_entity_decode( (string) $attrs[ $name ]['value'], ENT_QUOTES ) ) . '"';
		}
		$allow = self::allow( (string) ( $attrs['allow']['value'] ?? '' ) );
		if ( '' !== $allow ) {
			$html .= ' allow="' . esc_attr( $allow ) . '"';
		}
		return $html . ' sandbox="' . self::SANDBOX . '"></iframe>';
	}

	public static function allow( string $value ): string {
		$out = array();
		foreach ( explode( ';', strtolower( html_entity_decode( $value, ENT_QUOTES ) ) ) as $part ) {
			$token = (string) strtok( trim( $part ), " \t" );
			if ( in_array( $token, self::ALLOW_TOKENS, true ) ) {
				$out[ $token ] = $token;
			}
		}
		return implode( '; ', $out );
	}

	public static function embed( string $html, bool $raw_ok ): ?string {
		$html = trim( $html );
		if ( '' === $html || mb_strlen( $html ) > self::MAX_EMBED ) {
			return null;
		}
		$frames = self::iframes( $html );
		if ( '' !== $frames && self::same_content( $html, $frames ) ) {
			return $frames;
		}
		if ( $raw_ok ) {
			return $html;
		}
		return null;
	}

	public static function shortcode( string $text, bool $staff_ok ): ?string {
		$text = trim( $text );
		if ( ! $staff_ok || '' === $text || mb_strlen( $text ) > self::MAX_EMBED || ! preg_match( '/^\[[A-Za-z0-9_-]+[\s\]\/]/', $text ) ) {
			return null;
		}
		return $text;
	}

	public static function user_raw_ok( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'unfiltered_html' );
	}

	public static function user_staff( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'edit_others_posts' );
	}

	public static function youtube( string $url ): ?string {
		$url = self::https( $url );
		if ( null === $url ) {
			return null;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return self::host_listed( $host, array( 'youtube.com', 'youtu.be', 'youtube-nocookie.com' ) ) ? $url : null;
	}

	public static function vimeo( string $url ): ?string {
		$url = self::https( $url );
		if ( null === $url ) {
			return null;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return self::host_listed( $host, array( 'vimeo.com' ) ) ? $url : null;
	}

	public static function url( string $url ): ?string {
		$url   = trim( $url );
		$clean = '' === $url ? '' : esc_url_raw( $url, array( 'http', 'https' ) );
		return '' === $clean || mb_strlen( $clean ) > 2000 ? null : $clean;
	}

	private static function https( string $url ): ?string {
		$url = self::url( $url );
		if ( null === $url ) {
			return null;
		}
		return preg_replace( '#^http://#i', 'https://', $url );
	}

	private static function same_content( string $html, string $frames ): bool {
		$strip = static function ( string $s ): string {
			$s = preg_replace( '/<\/?(p|div|span|figure|br)\b[^>]*>/i', '', $s );
			$s = preg_replace( '/<iframe\b[^>]*>\s*<\/iframe>|<iframe\b[^>]*\/?>/i', '#F#', (string) $s );
			return (string) preg_replace( '/\s+/', '', (string) $s );
		};
		return $strip( $html ) === $strip( $frames );
	}
}
