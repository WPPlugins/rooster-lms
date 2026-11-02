<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads package files on the server, not the WordPress filesystem.

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Spreadsheet\ZipReader;

defined( 'ABSPATH' ) || exit;

final class RiseAssets {

	public const MAX_DATA = 33554432;

	public const MAX_NAMES = 50;

	private const RUNTIME = 'scormcontent/runtime-data.js';

	private const INDEX = 'scormcontent/index.html';

	private const LOCALES = 'scormcontent/locales/';

	private const MAX_LOCALES = 50;

	public static function data( callable $read, array $locales = array() ): ?array {
		$runtime = $read( self::RUNTIME );
		if ( is_string( $runtime ) && 1 === preg_match( '/__jsonp\(\s*"[^"]*"\s*,\s*"([A-Za-z0-9+\/=]+)"/', $runtime, $m ) ) {
			return self::decode( $m[1] );
		}
		$index = $read( self::INDEX );
		if ( is_string( $index ) && 1 === preg_match( '/deserialize\(\s*["\']([A-Za-z0-9+\/=]+)["\']/', $index, $m ) ) {
			return self::decode( $m[1] );
		}
		$all = array();
		foreach ( array_slice( $locales, 0, self::MAX_LOCALES ) as $file ) {
			$text = $read( $file );
			if ( is_string( $text ) && 1 === preg_match( '/__resolveJsonp\(\s*"[^"]*"\s*,\s*"([A-Za-z0-9+\/=]+)"/', $text, $m ) ) {
				$data = self::decode( $m[1] );
				if ( null !== $data ) {
					$all[] = $data;
				}
			}
		}
		return array() === $all ? null : array( 'locales' => $all );
	}

	public static function locale_files( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			$name = (string) $name;
			$rest = substr( $name, strlen( self::LOCALES ) );
			if ( str_starts_with( $name, self::LOCALES ) && str_ends_with( $rest, '.js' ) && ! str_contains( $rest, '/' ) ) {
				$out[] = $name;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	private static function decode( string $b64 ): ?array {
		$json = base64_decode( $b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Rise stores its course data as base64 JSON (its format, not obfuscation).
		if ( false === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}

	public static function references( array $data ): array {
		$out = array();
		self::walk( $data, false, $out );
		return array_values( $out );
	}

	private static function walk( $node, bool $fonts, array &$out ): void {
		if ( ! is_array( $node ) ) {
			return;
		}
		if ( array_key_exists( 'key', $node ) || array_key_exists( 'crushedKey', $node ) ) {
			$names = array();
			foreach ( array( 'crushedKey', 'key', 'src', 'originalUrl' ) as $field ) {
				if ( self::local( $node[ $field ] ?? null ) ) {
					$names[] = rawurldecode( (string) $node[ $field ] );
				}
			}
			self::add( $out, $fonts ? 'font' : 'media', $names );
		}
		foreach ( array( 'poster', 'avatar', 'path' ) as $field ) {
			if ( 'path' === $field && array_key_exists( 'key', $node ) ) {
				continue;
			}
			if ( self::local( $node[ $field ] ?? null ) ) {
				self::add( $out, 'media', array( rawurldecode( (string) $node[ $field ] ) ) );
			}
		}
		foreach ( $node as $key => $child ) {
			if ( 'tmp' === $key || 'originalImage' === $key ) {
				continue;
			}
			self::walk( $child, $fonts || 'fonts' === $key, $out );
		}
	}

	private static function add( array &$out, string $kind, array $names ): void {
		$names = array_values( array_unique( array_filter( $names, static fn( string $n ): bool => '' !== $n ) ) );
		if ( array() !== $names ) {
			$out[ $kind . "\0" . implode( "\0", $names ) ] = array(
				'kind'  => $kind,
				'names' => $names,
			);
		}
	}

	private static function local( $value ): bool {
		return is_string( $value ) && '' !== $value && 1 !== preg_match( '#^(https?:|data:|blob:|//)#i', $value );
	}

	public static function check( callable $read, callable $exists, array $locales = array() ): ?array {
		$data = self::data( $read, $locales );
		if ( null === $data ) {
			return null;
		}
		$present = 0;
		$stock   = 0;
		$missing = array();
		$refs    = self::references( $data );
		foreach ( $refs as $ref ) {
			$sub   = 'font' === $ref['kind'] ? 'scormcontent/lib/fonts/' : 'scormcontent/assets/';
			$paths = array();
			foreach ( $ref['names'] as $name ) {
				if ( ! str_contains( $name, '/' ) || 1 !== preg_match( '#^/?(assets/)?rise/#', $name ) ) {
					$paths[] = $sub . ltrim( $name, '/' );
				}
			}
			foreach ( $ref['names'] as $name ) {
				$paths[] = $sub . basename( $name );
			}
			$paths = array_values( array_unique( $paths ) );
			$found = false;
			foreach ( $paths as $path ) {
				if ( $exists( $path ) ) {
					$found = true;
					break;
				}
			}
			if ( $found ) {
				++$present;
			} elseif ( self::stock( $ref['names'] ) ) {
				++$stock;
			} else {
				$missing[ substr( $paths[0], strlen( 'scormcontent/' ) ) ] = true;
			}
		}
		$names = array_keys( $missing );
		sort( $names, SORT_STRING );
		return array(
			'refs'          => count( $refs ),
			'present'       => $present,
			'missing_count' => count( $names ),
			'missing'       => array_slice( $names, 0, self::MAX_NAMES ),
			'stock'         => $stock,
		);
	}

	private static function stock( array $names ): bool {
		foreach ( $names as $name ) {
			if ( ! str_starts_with( ltrim( $name, '/' ), 'assets/rise/' ) ) {
				return false;
			}
		}
		return true;
	}

	public static function check_dir( string $dir ): ?array {
		$root = trailingslashit( $dir );
		return self::check(
			static function ( string $rel ) use ( $root ): ?string {
				$file = $root . $rel;
				if ( ! is_file( $file ) || filesize( $file ) > self::MAX_DATA ) {
					return null;
				}
				$data = file_get_contents( $file );
				return false === $data ? null : $data;
			},
			static fn( string $rel ): bool => is_file( $root . $rel ),
			self::locale_files( self::dir_locales( $root ) )
		);
	}

	private static function dir_locales( string $root ): array {
		$dir   = $root . self::LOCALES;
		$found = is_dir( $dir ) ? scandir( $dir ) : false;
		$out   = array();
		foreach ( false === $found ? array() : $found as $name ) {
			if ( is_file( $dir . $name ) ) {
				$out[] = self::LOCALES . $name;
			}
		}
		return $out;
	}

	public static function check_zip( ZipReader $zip, string $prefix ): ?array {
		$sizes = $zip->sizes();
		return self::check(
			static function ( string $rel ) use ( $zip, $prefix, $sizes ): ?string {
				if ( ! isset( $sizes[ $prefix . $rel ] ) ) {
					return null;
				}
				try {
					return $zip->read( $prefix . $rel, self::MAX_DATA );
				} catch ( \Throwable $e ) {
					return null;
				}
			},
			static fn( string $rel ): bool => isset( $sizes[ $prefix . $rel ] ),
			self::locale_files(
				array_map(
					static fn( $name ): string => substr( (string) $name, strlen( $prefix ) ),
					array_filter( array_keys( $sizes ), static fn( $name ): bool => str_starts_with( (string) $name, $prefix ) )
				)
			)
		);
	}
}
