<?php

namespace RoosterLMS\Import\Amelia;

defined( 'ABSPATH' ) || exit;

final class Tagdiv {

	private const ENCLOSED = '/\[tdc_woo_shortcodes(\s[^\]]*)?\](.*?)\[\/tdc_woo_shortcodes\]/s';

	private const ATTRIBUTE = '/(\[tdb_single_current_post\b[^\]]*?\scontent_general=")([^"]*)(")/';

	private const AMELIA = '/\[ameliaevents\b([^\]]*)\]/i';

	public static function decode( string $payload ): string {
		$raw = base64_decode( trim( wp_strip_all_tags( $payload ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- tagDiv Composer stores its shortcode content in base64 (its format, not obfuscation).
		return false === $raw ? '' : rawurldecode( $raw );
	}

	public static function encode( string $text ): string {
		return '' === $text ? '' : base64_encode( rawurlencode( $text ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- tagDiv Composer stores its shortcode content in base64 (its format, not obfuscation).
	}

	public static function has_amelia( string $content ): bool {
		return array() !== self::find( $content );
	}

	public static function find( string $content ): array {
		$out  = array();
		$scan = static function ( string $text, bool $encoded ) use ( &$out ): void {
			if ( preg_match_all( self::AMELIA, $text, $all, PREG_SET_ORDER ) ) {
				foreach ( $all as $m ) {
					$out[] = array(
						'event'   => self::event_of( (string) ( $m[1] ?? '' ) ),
						'encoded' => $encoded,
					);
				}
			}
		};
		if ( preg_match_all( self::ENCLOSED, $content, $blocks, PREG_SET_ORDER ) ) {
			foreach ( $blocks as $m ) {
				$scan( self::decode( (string) $m[2] ), true );
			}
		}
		if ( preg_match_all( self::ATTRIBUTE, $content, $attrs, PREG_SET_ORDER ) ) {
			foreach ( $attrs as $m ) {
				$scan( self::decode( (string) $m[2] ), true );
			}
		}
		$scan( $content, false );
		return $out;
	}

	public static function event_of( string $attributes ): int {
		$atts = shortcode_parse_atts( trim( $attributes ) );
		if ( ! is_array( $atts ) ) {
			return 0;
		}
		$event = trim( (string) ( $atts['event'] ?? '' ) );
		return 1 === preg_match( '/^\d+$/', $event ) ? (int) $event : 0;
	}

	public static function replace( string $content, callable $map, bool $dedupe, array &$stats ): string {
		$placed  = array();
		$replace = static function ( string $text ) use ( $map, $dedupe, &$stats, &$placed ): string {
			return (string) preg_replace_callback(
				self::AMELIA,
				static function ( array $m ) use ( $map, $dedupe, &$stats, &$placed ): string {
					$event = self::event_of( (string) ( $m[1] ?? '' ) );
					$new   = $event > 0 ? $map( $event ) : null;
					if ( ! is_string( $new ) || '' === $new ) {
						$stats['kept'] = ( $stats['kept'] ?? 0 ) + 1;
						return $m[0];
					}
					if ( $dedupe && isset( $placed[ $new ] ) ) {
						$stats['removed'] = ( $stats['removed'] ?? 0 ) + 1;
						return '';
					}
					$placed[ $new ]    = true;
					$stats['replaced'] = ( $stats['replaced'] ?? 0 ) + 1;
					return $new;
				},
				$text
			);
		};
		$content = (string) preg_replace_callback(
			self::ENCLOSED,
			static function ( array $m ) use ( $replace ): string {
				$decoded = self::decode( (string) $m[2] );
				if ( '' === $decoded || ! preg_match( self::AMELIA, $decoded ) ) {
					return $m[0];
				}
				return '[tdc_woo_shortcodes' . ( $m[1] ?? '' ) . ']' . self::encode( $replace( $decoded ) ) . '[/tdc_woo_shortcodes]';
			},
			$content
		);
		$content = (string) preg_replace_callback(
			self::ATTRIBUTE,
			static function ( array $m ) use ( $replace ): string {
				$decoded = self::decode( (string) $m[2] );
				if ( '' === $decoded || ! preg_match( self::AMELIA, $decoded ) ) {
					return $m[0];
				}
				return $m[1] . self::encode( $replace( $decoded ) ) . $m[3];
			},
			$content
		);
		return $replace( $content );
	}
}
