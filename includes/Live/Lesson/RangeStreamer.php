<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- copies a range of a protected file to the response (or a caller's stream) in chunks: WP_Filesystem has no ranged reads or streams.

namespace RoosterLMS\Live\Lesson;

defined( 'ABSPATH' ) || exit;

final class RangeStreamer {

	public const CHUNK = 65536;

	private const INLINE = array( 'application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/webm', 'audio/mpeg', 'audio/mp4', 'audio/ogg', 'text/plain' );

	public static function plan( int $size, string $range, string $mime, string $filename, bool $inline = true ): array {
		$size    = max( 0, $size );
		$mime    = '' !== $mime ? $mime : 'application/octet-stream';
		$inline  = $inline && in_array( strtolower( $mime ), self::INLINE, true );
		$name    = str_replace( array( '"', '\\', "\r", "\n" ), '', sanitize_file_name( $filename ) );
		$headers = array(
			'Content-Type'           => $mime,
			'Accept-Ranges'          => 'bytes',
			'Cache-Control'          => 'private, no-store, max-age=0',
			'X-Content-Type-Options' => 'nosniff',
			'X-Robots-Tag'           => 'noindex, nofollow',
			'Content-Disposition'    => ( $inline ? 'inline' : 'attachment' ) . ( '' !== $name ? '; filename="' . $name . '"' : '' ),
		);
		$start   = 0;
		$end     = $size - 1;
		$status  = 200;
		$range   = trim( $range );
		if ( '' !== $range && 1 === preg_match( '/^bytes=\s*(\d*)\s*-\s*(\d*)\s*$/i', $range, $m ) && ( '' !== $m[1] || '' !== $m[2] ) ) {
			if ( '' === $m[1] ) {
				$n     = (int) $m[2];
				$start = max( 0, $size - $n );
				$end   = $size - 1;
				$ok    = $n > 0 && $size > 0;
			} else {
				$start = (int) $m[1];
				$end   = '' === $m[2] ? $size - 1 : min( (int) $m[2], $size - 1 );
				$ok    = $start < $size && ( '' === $m[2] || (int) $m[2] >= $start );
			}
			if ( ! $ok ) {
				$headers['Content-Range']  = 'bytes */' . $size;
				$headers['Content-Length'] = '0';
				return array(
					'status'  => 416,
					'start'   => 0,
					'length'  => 0,
					'headers' => $headers,
				);
			}
			$status                   = 206;
			$headers['Content-Range'] = 'bytes ' . $start . '-' . $end . '/' . $size;
		}
		$length                    = max( 0, $end - $start + 1 );
		$headers['Content-Length'] = (string) $length;
		return array(
			'status'  => $status,
			'start'   => $start,
			'length'  => $length,
			'headers' => $headers,
		);
	}

	public static function send( string $path, array $plan, bool $head = false ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( $plan['status'] );
		foreach ( $plan['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( $head || $plan['length'] <= 0 ) {
			return;
		}
		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			return;
		}
		self::copy_file( $path, $out, $plan, true );
		fclose( $out );
	}

	public static function copy_file( string $path, $out, array $plan, bool $flush = false ): void {
		$in = fopen( $path, 'rb' );
		if ( false === $in ) {
			return;
		}
		self::copy( $in, $out, $plan['start'], $plan['length'], $flush );
		fclose( $in );
	}

	public static function copy( $in, $out, int $start, int $length, bool $flush = false ): int {
		if ( $start > 0 && 0 !== fseek( $in, $start ) ) {
			return 0;
		}
		$left    = $length;
		$written = 0;
		while ( $left > 0 && ! feof( $in ) ) {
			$chunk = fread( $in, (int) min( self::CHUNK, $left ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$n = fwrite( $out, $chunk );
			if ( false === $n ) {
				break;
			}
			$written += $n;
			$left    -= strlen( $chunk );
			if ( $flush ) {
				flush();
			}
			if ( $flush && connection_aborted() ) {
				break;
			}
		}
		return $written;
	}
}
