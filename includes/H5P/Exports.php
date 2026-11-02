<?php

namespace RoosterLMS\H5P;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- local files the engine owns (the exports folder under uploads).

final class Exports {

	private const SUFFIX_BYTES = 12;

	public static function dir(): string {
		$dir = Paths::dir( 'exports' );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( is_dir( $dir ) ) {
			if ( ! file_exists( $dir . '/.htaccess' ) ) {
				file_put_contents( $dir . '/.htaccess', "# Rooster LMS: H5P exports are served through the REST API only.\nRequire all denied\n" );
			}
			if ( ! file_exists( $dir . '/index.html' ) ) {
				file_put_contents( $dir . '/index.html', '' );
			}
		}
		return $dir;
	}

	public static function filename( int $content_id ): string {
		$row = Contents::row( $content_id );
		if ( null === $row ) {
			return 'interactive-content-' . $content_id . '.h5p';
		}
		$slug = '' !== (string) $row['slug'] ? (string) $row['slug'] : Text::slug( (string) $row['title'] );
		return $slug . '-' . $content_id . '.h5p';
	}

	public static function build( int $content_id ): string {
		$row = Contents::row( $content_id );
		if ( null === $row || null !== $row['archived_at'] ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
		}
		$core    = Runtime::core();
		$fw      = Runtime::framework();
		$content = $core->loadContent( $content_id );
		if ( null === $content ) {
			DomainError::raise( ErrorCode::NOT_FOUND, array( 'content' => $content_id ) );
		}
		if ( '' === (string) ( $content['filtered'] ?? '' ) ) {
			Contents::refilter( $content_id );
			$content = $core->loadContent( $content_id );
		}
		if ( '' === (string) ( $content['filtered'] ?? '' ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'export',
					'content' => $content_id,
				)
			);
		}
		$content['dependencies'] = array();
		foreach ( $fw->loadContentDependencies( $content_id ) as $dependency ) {
			$content['dependencies'][] = array(
				'library' => array(
					'machineName'  => (string) $dependency['machineName'],
					'majorVersion' => (int) $dependency['majorVersion'],
					'minorVersion' => (int) $dependency['minorVersion'],
				),
				'type'    => (string) $dependency['dependencyType'],
			);
		}
		if ( '' === (string) ( $content['slug'] ?? '' ) ) {
			$content['slug'] = Text::slug( (string) $content['title'] );
		}
		$content['embedType'] = '' !== (string) ( $content['embedType'] ?? '' ) ? (string) $content['embedType'] : 'div';
		self::dir();
		$exporter = new \H5PExport( $fw, $core );
		if ( true !== $exporter->createExportFile( $content ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'   => 'export',
					'content'  => $content_id,
					'messages' => $fw->errors(),
				)
			);
		}
		$built = self::dir() . '/' . $content['slug'] . '-' . $content_id . '.h5p';
		if ( ! file_exists( $built ) ) {
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'export',
					'content' => $content_id,
				)
			);
		}
		$private = self::dir() . '/' . $content['slug'] . '-' . $content_id . '-' . bin2hex( random_bytes( self::SUFFIX_BYTES ) ) . '.h5p';
		if ( ! \RoosterLMS\Core\Files::move( $built, $private ) ) {
			wp_delete_file( $built );
			DomainError::raise(
				ErrorCode::INVALID,
				array(
					'reason'  => 'export',
					'content' => $content_id,
				)
			);
		}
		self::purge( $content_id, $private );
		return $private;
	}

	public static function purge( int $content_id, string $keep = '' ): void {
		$dir = Paths::dir( 'exports' );
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/*-' . $content_id . '.h5p' ) as $file ) {
			wp_delete_file( $file );
		}
		foreach ( (array) glob( $dir . '/*-' . $content_id . '-*.h5p' ) as $file ) {
			if ( $file !== $keep && 1 === preg_match( '/-' . $content_id . '-[0-9a-f]{' . ( 2 * self::SUFFIX_BYTES ) . '}\.h5p$/', $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	public static function headers( string $filename, int $size ): array {
		return array(
			'Content-Type'           => 'application/zip',
			'Content-Disposition'    => 'attachment; filename="' . str_replace( '"', '', $filename ) . '"',
			'Content-Length'         => (string) $size,
			'Cache-Control'          => 'no-store, private, max-age=0',
			'X-Content-Type-Options' => 'nosniff',
		);
	}
}
