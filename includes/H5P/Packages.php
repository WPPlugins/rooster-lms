<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- local files the engine owns (zip archives, temp copies); WP_Filesystem is for remote credentials, not for the uploads folder the core writes to.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles.

final class Packages {

	private const UNSAFE = '/[^\x21-\x7E]|[\\\\:*?"<>|]/';

	public static function zip_folders( array $folders, string $target ): int {
		$zip = new \ZipArchive();
		if ( file_exists( $target ) ) {
			wp_delete_file( $target );
		}
		if ( true !== $zip->open( $target, \ZipArchive::CREATE ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'zip',
					'path'   => $target,
				)
			);
		}
		$count = 0;
		foreach ( $folders as $name => $dir ) {
			$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
			$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
			foreach ( $it as $file ) {
				$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) );
				if ( 1 === preg_match( '#(^|/)[._]#', $rel ) ) {
					continue;
				}
				if ( $file->isDir() ) {
					continue;
				}
				$zip->addFile( $file->getPathname(), $name . '/' . $rel );
				++$count;
			}
		}
		$zip->close();
		return $count;
	}

	public static function normalise_names( string $package ): array {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $package ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'zip',
					'path'   => $package,
				)
			);
		}
		$renamed = array();
		$taken   = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = (string) $zip->getNameIndex( $i );
			if ( ! str_starts_with( $entry, 'content/' ) || str_ends_with( $entry, '/' ) ) {
				continue;
			}
			$taken[ $entry ] = true;
		}
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = (string) $zip->getNameIndex( $i );
			if ( ! str_starts_with( $entry, 'content/' ) || 'content/content.json' === $entry || str_ends_with( $entry, '/' ) || 0 === preg_match( self::UNSAFE, $entry ) ) {
				continue;
			}
			$safe = self::safe_path( $entry, $taken );
			if ( $safe !== $entry ) {
				$taken[ $safe ]                 = true;
				$renamed[ substr( $entry, 8 ) ] = substr( $safe, 8 );
			}
		}
		if ( array() === $renamed ) {
			$zip->close();
			return array(
				'path'    => $package,
				'renamed' => array(),
			);
		}
		$target = preg_replace( '/\.h5p$/i', '', $package ) . '.ascii.h5p';
		$out    = new \ZipArchive();
		if ( file_exists( $target ) ) {
			wp_delete_file( $target );
		}
		if ( true !== $out->open( $target, \ZipArchive::CREATE ) ) {
			$zip->close();
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason' => 'zip',
					'path'   => $target,
				)
			);
		}
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = (string) $zip->getNameIndex( $i );
			if ( str_ends_with( $entry, '/' ) ) {
				continue;
			}
			$data = (string) $zip->getFromIndex( $i );
			if ( 'content/content.json' === $entry ) {
				$data = self::rewrite_paths( $data, $renamed );
			}
			$name = str_starts_with( $entry, 'content/' ) && isset( $renamed[ substr( $entry, 8 ) ] ) ? 'content/' . $renamed[ substr( $entry, 8 ) ] : $entry;
			$out->addFromString( $name, $data );
		}
		$out->close();
		$zip->close();
		return array(
			'path'    => $target,
			'renamed' => $renamed,
		);
	}

	private static function safe_path( string $entry, array $taken ): string {
		$segments = explode( '/', $entry );
		$last     = count( $segments ) - 1;
		foreach ( $segments as $n => $segment ) {
			if ( 0 === preg_match( self::UNSAFE, $segment ) ) {
				continue;
			}
			$ext = '';
			if ( $n === $last && 1 === preg_match( '/\.([A-Za-z0-9]{1,10})$/', $segment, $m ) ) {
				$ext     = '.' . strtolower( $m[1] );
				$segment = substr( $segment, 0, -strlen( $m[0] ) );
			}
			$slug = Text::slug( $segment );
			if ( Text::SLUG_FALLBACK === $slug ) {
				$slug = 'file';
			}
			$segments[ $n ] = $slug . $ext;
		}
		$base      = implode( '/', $segments );
		$candidate = $base;
		$n         = 1;
		while ( isset( $taken[ $candidate ] ) ) {
			++$n;
			$candidate = 1 === preg_match( '/^(.*?)(\.[A-Za-z0-9]{1,10})?$/', $base, $m ) ? $m[1] . '-' . $n . ( $m[2] ?? '' ) : $base . '-' . $n;
		}
		return $candidate;
	}

	private static function rewrite_paths( string $json, array $renamed ): string {
		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			return $json;
		}
		$walk = static function ( &$node ) use ( &$walk, $renamed ): void {
			if ( is_array( $node ) ) {
				foreach ( $node as &$child ) {
					$walk( $child );
				}
				unset( $child );
				return;
			}
			if ( ! is_string( $node ) ) {
				return;
			}
			$suffix = str_ends_with( $node, '#tmp' ) ? '#tmp' : '';
			$path   = '' === $suffix ? $node : substr( $node, 0, -4 );
			if ( isset( $renamed[ $path ] ) ) {
				$node = $renamed[ $path ] . $suffix;
			}
		};
		$walk( $decoded );
		return Text::json( $decoded );
	}
}
