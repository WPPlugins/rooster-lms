<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams to php://output and php://temp, not the WordPress filesystem.

namespace RoosterLMS\Spreadsheet;

defined( 'ABSPATH' ) || exit;

final class ZipWriter {

	private $out;

	private int $offset = 0;

	private array $central = array();

	private array $stamp;

	public function __construct( $out ) {
		$this->out   = $out;
		$now         = getdate( time() );
		$this->stamp = array(
			( $now['hours'] << 11 ) | ( $now['minutes'] << 5 ) | intdiv( $now['seconds'], 2 ),
			( ( max( 1980, $now['year'] ) - 1980 ) << 9 ) | ( $now['mon'] << 5 ) | $now['mday'],
		);
	}

	public function add_string( string $name, string $data ): void {
		$stream = fopen( 'php://temp/maxmemory:2097152', 'w+b' );
		fwrite( $stream, $data );
		rewind( $stream );
		$this->add_stream( $name, $stream );
		fclose( $stream );
	}

	public function add_stream( string $name, $stream ): void {
		$crc     = hash_init( 'crc32b' );
		$deflate = deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) );
		$buffer  = fopen( 'php://temp/maxmemory:2097152', 'w+b' );
		$size    = 0;
		while ( ! feof( $stream ) ) {
			$chunk = fread( $stream, 65536 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$size += strlen( $chunk );
			hash_update( $crc, $chunk );
			fwrite( $buffer, (string) deflate_add( $deflate, $chunk, ZLIB_NO_FLUSH ) );
		}
		fwrite( $buffer, (string) deflate_add( $deflate, '', ZLIB_FINISH ) );
		$compressed = (int) ftell( $buffer );
		rewind( $buffer );
		$crc32           = (int) hexdec( hash_final( $crc ) );
		$local           = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 8, $this->stamp[0], $this->stamp[1], $crc32, $compressed, $size, strlen( $name ), 0 ) . $name;
		$this->central[] = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 8, $this->stamp[0], $this->stamp[1], $crc32, $compressed, $size, strlen( $name ), 0, 0, 0, 0, 0, $this->offset ) . $name;
		$this->write( $local );
		while ( ! feof( $buffer ) ) {
			$chunk = fread( $buffer, 65536 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$this->write( $chunk );
		}
		fclose( $buffer );
	}

	public function finish(): void {
		$start = $this->offset;
		$dir   = implode( '', $this->central );
		$this->write( $dir );
		$this->write( pack( 'VvvvvVVv', 0x06054b50, 0, 0, count( $this->central ), count( $this->central ), strlen( $dir ), $start, 0 ) );
		fflush( $this->out );
	}

	private function write( string $bytes ): void {
		fwrite( $this->out, $bytes );
		$this->offset += strlen( $bytes );
	}
}
