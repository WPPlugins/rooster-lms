<?php

namespace Rooster\Admin;

defined( 'ABSPATH' ) || exit;

final class Colour {

	private const PALETTE = array( '#75beff', '#ff8080', '#8fe03a', '#ffde00', '#b794f6', '#a1a1aa', '#5eead4', '#fdba74' );

	public static function hex( string $value, string $fallback ): string {
		$value = strtolower( trim( $value ) );
		if ( 1 === preg_match( '/^#[0-9a-f]{6}$/', $value ) ) {
			return $value;
		}
		if ( 1 === preg_match( '/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m ) ) {
			return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
		}
		return $fallback;
	}

	public static function palette( int $n ): string {
		return self::PALETTE[ $n % count( self::PALETTE ) ];
	}

	public static function rgb( string $hex ): array {
		$hex = ltrim( $hex, '#' );
		return array( (int) hexdec( substr( $hex, 0, 2 ) ), (int) hexdec( substr( $hex, 2, 2 ) ), (int) hexdec( substr( $hex, 4, 2 ) ) );
	}

	public static function luminance( string $hex ): float {
		$out = array();
		foreach ( self::rgb( $hex ) as $c ) {
			$c     = $c / 255;
			$out[] = $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		}
		return 0.2126 * $out[0] + 0.7152 * $out[1] + 0.0722 * $out[2];
	}

	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	public static function darken( string $hex, float $amount ): string {
		$out = '#';
		foreach ( self::rgb( $hex ) as $c ) {
			$out .= str_pad( dechex( (int) round( $c * ( 1 - $amount ) ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	public static function ink( string $hex ): string {
		if ( self::contrast( $hex, '#ffffff' ) >= 4.5 ) {
			return $hex;
		}
		[ $h, $s, $l ] = self::hsl( $hex );
		$red           = $h < 18.0 || $h >= 345.0;
		if ( $s >= 0.15 && ( $red || $h <= 70.0 ) ) {
			if ( ! $red ) {
				$h = 17.0 + ( $h - 17.0 ) * 0.2;
			}
			$s = max( $s, 0.85 );
			for ( $i = 0; $i < 80 && self::contrast( self::from_hsl( $h, $s, $l ), '#ffffff' ) < 4.5; $i++ ) {
				$l -= 0.01;
			}
			return self::from_hsl( $h, $s, $l );
		}
		$ink = $hex;
		for ( $i = 0; $i < 12 && self::contrast( $ink, '#ffffff' ) < 4.5; $i++ ) {
			$ink = self::darken( $ink, 0.12 );
		}
		return $ink;
	}

	public static function hsl( string $hex ): array {
		[ $r, $g, $b ] = array_map( static fn( int $c ): float => $c / 255, self::rgb( $hex ) );
		$max           = max( $r, $g, $b );
		$min           = min( $r, $g, $b );
		$l             = ( $max + $min ) / 2;
		$d             = $max - $min;
		if ( $d <= 0.0 ) {
			return array( 0.0, 0.0, $l );
		}
		$s = $d / ( 1 - abs( 2 * $l - 1 ) );
		if ( $max === $r ) {
			$h = 60 * fmod( ( $g - $b ) / $d + 6, 6 );
		} elseif ( $max === $g ) {
			$h = 60 * ( ( $b - $r ) / $d + 2 );
		} else {
			$h = 60 * ( ( $r - $g ) / $d + 4 );
		}
		return array( $h, $s, $l );
	}

	public static function from_hsl( float $h, float $s, float $l ): string {
		$l = max( 0.0, min( 1.0, $l ) );
		$c = ( 1 - abs( 2 * $l - 1 ) ) * max( 0.0, min( 1.0, $s ) );
		$x = $c * ( 1 - abs( fmod( $h / 60, 2 ) - 1 ) );
		$m = $l - $c / 2;
		$k = (int) floor( fmod( $h, 360 ) / 60 );
		$p = array( array( $c, $x, 0 ), array( $x, $c, 0 ), array( 0, $c, $x ), array( 0, $x, $c ), array( $x, 0, $c ), array( $c, 0, $x ) )[ max( 0, min( 5, $k ) ) ];
		$out = '#';
		foreach ( $p as $v ) {
			$out .= str_pad( dechex( (int) round( ( $v + $m ) * 255 ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	public static function ink_dark( string $hex ): string {
		$ink = $hex;
		for ( $i = 0; $i < 12 && self::contrast( $ink, '#09090b' ) < 4.5; $i++ ) {
			$ink = self::tint( $ink, 0.12 );
		}
		return $ink;
	}

	public static function lift( string $hex ): string {
		$out = strtolower( $hex );
		for ( $i = 0; $i < 12 && self::contrast( $out, '#1d2327' ) < 3.2; $i++ ) {
			$parts = array();
			foreach ( self::rgb( $out ) as $c ) {
				$parts[] = str_pad( dechex( (int) round( $c + ( 255 - $c ) * 0.14 ) ), 2, '0', STR_PAD_LEFT );
			}
			$out = '#' . implode( '', $parts );
		}
		return $out;
	}

	public static function mix( string $hex, string $other, float $amount ): string {
		$out = '#';
		$b   = self::rgb( $other );
		foreach ( self::rgb( $hex ) as $i => $c ) {
			$out .= str_pad( dechex( (int) round( $c + ( $b[ $i ] - $c ) * $amount ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	public static function tint( string $hex, float $amount ): string {
		$out = '#';
		foreach ( self::rgb( $hex ) as $c ) {
			$out .= str_pad( dechex( (int) round( $c + ( 255 - $c ) * $amount ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	public static function on( string $hex ): string {
		return self::contrast( $hex, '#09090b' ) >= self::contrast( $hex, '#ffffff' ) ? '#09090b' : '#ffffff';
	}

	public static function is_warm( string $hex ): bool {
		[ $h, $s ] = self::hsl( $hex );
		return $s >= 0.15 && ( $h < 45.0 || $h > 330.0 );
	}

	public static function wash( string $hex ): string {
		return self::is_warm( $hex ) ? 'var(--ra-background)' : 'color-mix(in srgb,' . $hex . ' 7%,var(--ra-background))';
	}

	public static function inks( string $hex ): array {
		$light = self::ink( $hex );
		$dark  = self::ink_dark( $hex );
		return array( 'light-dark(' . $light . ',' . $dark . ')', 'light-dark(' . self::on( $light ) . ',' . self::on( $dark ) . ')' );
	}

	private static function screen_section( Registry $registry, array $product ): string {
		$slug    = (string) $product['slug'];
		$section = $registry->current_section( $slug, $registry->visible( $slug ) );
		if ( '' === $section || ! isset( $product['sections'][ $section ] ) ) {
			return ';--ra-screen-wash:' . self::wash( (string) $product['colour'] );
		}
		$colour = (string) $product['sections'][ $section ]['colour'];
		$pair   = self::inks( $colour );
		return ';--ra-screen-sec:' . $colour . ';--ra-screen-sec-ink:' . $pair[0] . ';--ra-screen-sec-on:' . $pair[1] . ';--ra-screen-wash:' . self::wash( $colour );
	}

	public static function css( Registry $registry ): string {
		$css     = '';
		$current = $registry->current_product();
		foreach ( $registry->products() as $slug => $product ) {
			$class = '.rooster-admin-product-' . $slug;
			$word  = array() !== $product['word']['gradient'] ? ';--ra-word-from:' . $product['word']['gradient'][0] . ';--ra-word-to:' . $product['word']['gradient'][1] : '';
			$pair  = self::inks( $product['colour'] );
			$css  .= $class . '{--ra-product:' . $product['colour'] . ';--ra-product-ink:' . $pair[0] . ';--ra-product-on:' . $pair[1] . $word . '}';
			if ( $slug === $current ) {
				$css .= '.rooster-admin-has-chrome{--ra-product:' . $product['colour'] . ';--ra-product-ink:' . $pair[0] . ';--ra-product-on:' . $pair[1] . $word . ( '' !== $product['hero_image'] ? ';--ra-hero:url(' . esc_url( $product['hero_image'] ) . ')' : '' ) . self::screen_section( $registry, $product ) . '}';
			}
			foreach ( $product['sections'] as $key => $section ) {
				$sec  = self::inks( $section['colour'] );
				$css .= '.rooster-admin-sec-' . $slug . '--' . $key . '{--ra-sec:' . $section['colour'] . ';--ra-sec-ink:' . $sec[0] . ';--ra-sec-on:' . $sec[1] . ';--ra-sec-wash:' . self::wash( $section['colour'] ) . ';--ra-accent:' . $sec[0] . ';--ra-accent-on:' . $sec[1] . ';--ra-shadow-focus:0 0 0 1px ' . $sec[0] . '}';
			}
			foreach ( $product['audiences'] as $key => $persona ) {
				$css .= '.rooster-admin-persona-' . $slug . '--' . $key . '{--ra-persona:' . $persona['colour'] . '}';
			}
		}
		return $css;
	}
}
