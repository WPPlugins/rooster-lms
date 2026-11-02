<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- reading an uploaded temporary file, not the WordPress filesystem.

namespace RoosterLMS\Spreadsheet;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class ZipReader {

	private ?\ZipArchive $zip = null;

	private array $entries = array();

	private function __construct( private readonly string $path ) {}

	public static function open( string $path, bool $own = false ): self {
		$reader = new self( $path );
		if ( ! is_readable( $path ) ) {
			self::reject( 'type' );
		}
		$head = (string) file_get_contents( $path, false, null, 0, 8 );
		if ( "\xD0\xCF\x11\xE0" === substr( $head, 0, 4 ) ) {
			self::reject( 'encrypted' );
		}
		if ( "PK\x03\x04" !== substr( $head, 0, 4 ) ) {
			self::reject( 'type' );
		}
		if ( ! $own && class_exists( \ZipArchive::class ) ) {
			$zip = new \ZipArchive();
			if ( true !== $zip->open( $path, \ZipArchive::RDONLY ) ) {
				self::reject( 'type' );
			}
			$reader->zip = $zip;
			return $reader;
		}
		$reader->index();
		return $reader;
	}

	public function has( string $name ): bool {
		return null !== $this->zip ? false !== $this->zip->locateName( $name ) : isset( $this->entries[ $name ] );
	}

	public function sizes(): array {
		$out = array();
		if ( null !== $this->zip ) {
			for ( $i = 0; $i < $this->zip->numFiles; $i++ ) {
				$stat = $this->zip->statIndex( $i );
				if ( is_array( $stat ) ) {
					$out[ (string) $stat['name'] ] = (int) $stat['size'];
				}
			}
			return $out;
		}
		foreach ( $this->entries as $name => $entry ) {
			$out[ (string) $name ] = $entry[3];
		}
		return $out;
	}

	public function read( string $name, int $max_bytes ): string {
		if ( null !== $this->zip ) {
			$stat = $this->zip->statName( $name );
			if ( false === $stat ) {
				DomainError::raise( ErrorCode::NOT_FOUND );
			}
			if ( ! empty( $stat['encryption_method'] ) ) {
				self::reject( 'encrypted' );
			}
			if ( (int) $stat['size'] > $max_bytes ) {
				self::reject( 'size' );
			}
			$stream = $this->zip->getStream( $name );
			if ( false === $stream ) {
				self::reject( 'type' );
			}
			$data = '';
			while ( ! feof( $stream ) ) {
				$chunk = fread( $stream, 65536 );
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				$data .= $chunk;
				if ( strlen( $data ) > $max_bytes ) {
					fclose( $stream );
					self::reject( 'size' );
				}
			}
			fclose( $stream );
			return $data;
		}
		$entry = $this->entries[ $name ] ?? null;
		if ( null === $entry ) {
			DomainError::raise( ErrorCode::NOT_FOUND );
		}
		list( $method, $flags, $compressed, $size, $offset ) = $entry;
		if ( ( $flags & 1 ) !== 0 ) {
			self::reject( 'encrypted' );
		}
		if ( $size > $max_bytes ) {
			self::reject( 'size' );
		}
		$handle = fopen( $this->path, 'rb' );
		if ( false === $handle || 0 !== fseek( $handle, $offset ) ) {
			self::reject( 'type' );
		}
		$local = (string) fread( $handle, 30 );
		if ( 30 !== strlen( $local ) || "PK\x03\x04" !== substr( $local, 0, 4 ) ) {
			fclose( $handle );
			self::reject( 'type' );
		}
		$lengths = unpack( 'vname/vextra', substr( $local, 26, 4 ) );
		fseek( $handle, $offset + 30 + (int) $lengths['name'] + (int) $lengths['extra'] );
		$raw = $compressed > 0 ? (string) fread( $handle, $compressed ) : '';
		fclose( $handle );
		if ( 0 === $method ) {
			if ( strlen( $raw ) > $max_bytes ) {
				self::reject( 'size' );
			}
			return $raw;
		}
		if ( 8 !== $method ) {
			self::reject( 'type' );
		}
		$context = inflate_init( ZLIB_ENCODING_RAW );
		if ( false === $context ) {
			self::reject( 'type' );
		}
		$out = '';
		foreach ( str_split( $raw, 65536 ) as $piece ) {
			$part = inflate_add( $context, $piece, ZLIB_SYNC_FLUSH );
			if ( false === $part ) {
				self::reject( 'type' );
			}
			$out .= $part;
			if ( strlen( $out ) > $max_bytes ) {
				self::reject( 'size' );
			}
		}
		$tail = inflate_add( $context, '', ZLIB_FINISH );
		$out .= false === $tail ? '' : $tail;
		if ( strlen( $out ) > $max_bytes ) {
			self::reject( 'size' );
		}
		return $out;
	}

	private function index(): void {
		$size = (int) filesize( $this->path );
		$read = min( $size, 65557 );
		$tail = (string) file_get_contents( $this->path, false, null, $size - $read, $read );
		$eocd = strrpos( $tail, "PK\x05\x06" );
		if ( false === $eocd || strlen( $tail ) < $eocd + 22 ) {
			self::reject( 'type' );
		}
		$end = unpack( 'ventries/Vsize/Voffset', substr( $tail, $eocd + 10, 10 ) );
		$dir = (string) file_get_contents( $this->path, false, null, (int) $end['offset'], (int) $end['size'] );
		$at  = 0;
		for ( $i = 0; $i < (int) $end['entries']; $i++ ) {
			if ( "PK\x01\x02" !== substr( $dir, $at, 4 ) ) {
				self::reject( 'type' );
			}
			$h                      = unpack( 'vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', substr( $dir, $at + 8, 38 ) );
			$name                   = substr( $dir, $at + 46, (int) $h['name'] );
			$this->entries[ $name ] = array( (int) $h['method'], (int) $h['flags'], (int) $h['compressed'], (int) $h['size'], (int) $h['offset'] );
			$at                    += 46 + (int) $h['name'] + (int) $h['extra'] + (int) $h['comment'];
		}
	}

	private static function reject( string $reason ): never {
		DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => $reason ) );
	}
}
