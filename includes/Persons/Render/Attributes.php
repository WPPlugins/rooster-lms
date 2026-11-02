<?php

namespace RoosterLMS\Persons\Render;

defined( 'ABSPATH' ) || exit;

final class Attributes {

	public const MAX_IDS = 100;

	public const BLOCKS = array( 'persons', 'person-groups', 'person' );

	public static function spec( string $block ): array {
		return AttributeSpec::BLOCKS[ $block ] ?? array();
	}

	public static function defaults( string $block ): array {
		return array_map( static fn( array $a ) => $a[1], self::spec( $block ) );
	}

	public static function normalize( string $block, array $raw ): array {
		$out = array();
		foreach ( self::spec( $block ) as $name => $a ) {
			$out[ $name ] = array_key_exists( $name, $raw ) ? self::value( $a, $raw[ $name ] ) : $a[1];
		}
		return $out;
	}

	private static function value( array $a, $value ) {
		[ , $default, $kind, $enum, $min, $max ] = $a;
		switch ( $kind ) {
			case 'bool':
				$bool = is_bool( $value ) ? $value : filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				return null === $bool ? $default : $bool;
			case 'int':
				if ( ! is_numeric( $value ) ) {
					return $default;
				}
				$int = max( (int) $min, min( (int) $max, (int) $value ) );
				return null === $enum || in_array( $int, $enum, true ) ? $int : $default;
			case 'enum':
				return is_string( $value ) && in_array( $value, (array) $enum, true ) ? $value : $default;
			case 'ids':
				return implode( ',', self::ids( $value ) );
			case 'color':
				return self::color( $value );
			case 'size':
				$size = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
				if ( in_array( $size, array( 's', 'm', 'l' ), true ) ) {
					return $size;
				}
				return is_numeric( $size ) ? (string) max( 48, min( 320, (int) $size ) ) : $default;
			case 'plain':
				return is_scalar( $value ) ? (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ) : $default;
			default:
				return is_scalar( $value ) ? mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, (int) $max ) : $default;
		}
	}

	public static function ids( $value ): array {
		if ( is_int( $value ) ) {
			$value = array( $value );
		} elseif ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $id ) {
			$id = is_numeric( $id ) ? (int) $id : 0;
			if ( $id > 0 && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
				if ( count( $out ) >= self::MAX_IDS ) {
					break;
				}
			}
		}
		return $out;
	}

	public static function color( $value ): string {
		$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( '' === $value ) {
			return '';
		}
		$hex = sanitize_hex_color( $value );
		if ( is_string( $hex ) && '' !== $hex ) {
			return $hex;
		}
		if ( 1 === preg_match( '/^var\(--[a-z0-9-]{1,64}\)$/', $value ) || 1 === preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $value ) ) {
			return $value;
		}
		return '';
	}

	public static function snake( string $name ): string {
		return strtolower( (string) preg_replace( '/(?<!^)[A-Z]/', '_$0', $name ) );
	}

	public static function render_shortcode( string $block, $atts, callable $fallback ): string {
		$attrs = self::from_shortcode( $block, $atts );
		if ( \RoosterLMS\Blocks\BlockRegistry::is_registered( $block ) ) {
			return render_block(
				array(
					'blockName'    => 'rooster-lms/' . $block,
					'attrs'        => $attrs,
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				)
			);
		}
		return (string) $fallback( $attrs );
	}

	public static function from_shortcode( string $block, $atts ): array {
		$atts = is_array( $atts ) ? array_change_key_case( $atts, CASE_LOWER ) : array();
		$out  = array();
		foreach ( array_keys( self::spec( $block ) ) as $name ) {
			$key = self::snake( $name );
			if ( array_key_exists( $key, $atts ) && is_scalar( $atts[ $key ] ) ) {
				$out[ $name ] = $atts[ $key ];
			}
		}
		return $out;
	}
}
