<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads package files on the server, not the WordPress filesystem.

namespace RoosterLMS\Import\MasterStudy;

use RoosterLMS\Spreadsheet\ZipReader;

defined( 'ABSPATH' ) || exit;

final class PackageSource {

	public const ZIP_DIRS = array( 'masterstudy-lms/scorm', 'wpcfto_files' );

	private const MAX_FILES = 50000;

	private ?array $zips = null;

	private array $memo = array();

	public function __construct( private readonly string $uploads, private ?bool $use_zips = null ) {
		$this->use_zips = $use_zips ?? class_exists( \ZipArchive::class );
	}

	public static function name_part( string $name ): string {
		$name = (string) preg_replace( '/\.zip$/i', '', basename( str_replace( '\\', '/', $name ) ) );
		return strtolower( (string) preg_replace( '/^[0-9a-f]{32}/i', '', $name ) );
	}

	public function choose( string $rel ): array {
		if ( isset( $this->memo[ $rel ] ) ) {
			return $this->memo[ $rel ];
		}
		$dir    = trailingslashit( $this->uploads ) . $rel;
		$folder = is_dir( $dir );
		$files  = $folder ? self::files( $dir ) : null;
		$out    = array(
			'kind'         => $folder ? 'dir' : 'none',
			'path'         => $folder ? $dir : '',
			'fingerprint'  => null === $files ? '' : self::fingerprint( $files ),
			'prefix'       => '',
			'folder'       => $folder,
			'zip_rejected' => 0,
		);
		if ( $this->use_zips ) {
			foreach ( $this->candidates( $rel ) as $zip => $exact ) {
				if ( null === $files && ! $exact ) {
					continue;
				}
				$prefix = self::covers( $zip, $files ?? array() );
				if ( null === $prefix ) {
					++$out['zip_rejected'];
					continue;
				}
				$out['kind']        = 'zip';
				$out['path']        = $zip;
				$out['prefix']      = $prefix;
				$out['fingerprint'] = sha1( 'zip:' . basename( $zip ) . ':' . (string) filesize( $zip ) );
				break;
			}
		}
		$this->memo[ $rel ] = $out;
		return $out;
	}

	public static function assets( array $source ): ?array {
		if ( 'dir' === $source['kind'] ) {
			return RiseAssets::check_dir( (string) $source['path'] );
		}
		if ( 'zip' === $source['kind'] ) {
			try {
				return RiseAssets::check_zip( ZipReader::open( (string) $source['path'] ), (string) $source['prefix'] );
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		return null;
	}

	private function candidates( string $rel ): array {
		if ( null === $this->zips ) {
			$this->zips = array();
			foreach ( self::ZIP_DIRS as $sub ) {
				$found = glob( trailingslashit( $this->uploads ) . $sub . '/*.[zZ][iI][pP]' );
				foreach ( false === $found ? array() : $found as $zip ) {
					if ( is_file( $zip ) ) {
						$this->zips[ self::name_part( $zip ) ][] = $zip;
					}
				}
			}
		}
		$base  = strtolower( basename( $rel ) );
		$list  = $this->zips[ self::name_part( $rel ) ] ?? array();
		$exact = array();
		$other = array();
		foreach ( $list as $zip ) {
			if ( strtolower( (string) preg_replace( '/\.zip$/i', '', basename( $zip ) ) ) === $base ) {
				$exact[] = $zip;
			} else {
				$other[] = $zip;
			}
		}
		usort(
			$other,
			static function ( string $a, string $b ): int {
				$by_time = (int) filemtime( $b ) <=> (int) filemtime( $a );
				return 0 !== $by_time ? $by_time : strcmp( $a, $b );
			}
		);
		$out = array();
		foreach ( $exact as $zip ) {
			$out[ $zip ] = true;
		}
		foreach ( $other as $zip ) {
			$out[ $zip ] = false;
		}
		return $out;
	}

	public static function covers( string $zip, array $files ): ?string {
		try {
			$sizes = ZipReader::open( $zip )->sizes();
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( count( $sizes ) > self::MAX_FILES ) {
			return null;
		}
		$prefix = null;
		foreach ( array_keys( $sizes ) as $name ) {
			if ( 'imsmanifest.xml' === basename( $name ) && ( null === $prefix || strlen( $name ) < strlen( $prefix . 'imsmanifest.xml' ) ) ) {
				$prefix = substr( $name, 0, -strlen( 'imsmanifest.xml' ) );
			}
		}
		if ( null === $prefix || ( '' !== $prefix && ! str_ends_with( $prefix, '/' ) ) ) {
			return null;
		}
		foreach ( $files as $path => $size ) {
			if ( ( $sizes[ $prefix . $path ] ?? -1 ) !== $size ) {
				return null;
			}
		}
		return $prefix;
	}

	public static function files( string $dir ): ?array {
		$root = trailingslashit( wp_normalize_path( $dir ) );
		$out  = array();
		try {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}
				if ( count( $out ) >= self::MAX_FILES ) {
					return null;
				}
				$path        = wp_normalize_path( $file->getPathname() );
				$rel         = str_starts_with( $path, $root ) ? substr( $path, strlen( $root ) ) : $file->getFilename();
				$out[ $rel ] = (int) $file->getSize();
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	public static function fingerprint( array $files ): string {
		$lines = '';
		foreach ( $files as $path => $size ) {
			$lines .= $path . "\t" . $size . "\n";
		}
		return sha1( $lines );
	}
}
