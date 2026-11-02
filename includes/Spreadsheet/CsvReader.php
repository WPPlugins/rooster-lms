<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- reading an uploaded temporary file and php://temp, not the WordPress filesystem.

namespace RoosterLMS\Spreadsheet;

use RoosterLMS\Domain\DomainError;
use RoosterLMS\Domain\ErrorCode;

defined( 'ABSPATH' ) || exit;

final class CsvReader {

	private const MAX_BYTES = 20971520;

	public static function open( string $path, int $max_rows = 2000 ): Sheet {
		if ( ! is_readable( $path ) ) {
			self::reject( 'type' );
		}
		if ( (int) filesize( $path ) > self::MAX_BYTES ) {
			self::reject( 'size' );
		}
		$bytes = (string) file_get_contents( $path );
		if ( str_starts_with( $bytes, "\xEF\xBB\xBF" ) ) {
			$bytes = substr( $bytes, 3 );
		} elseif ( str_starts_with( $bytes, "\xFF\xFE" ) ) {
			$bytes = (string) mb_convert_encoding( substr( $bytes, 2 ), 'UTF-8', 'UTF-16LE' );
		} elseif ( str_starts_with( $bytes, "\xFE\xFF" ) ) {
			$bytes = (string) mb_convert_encoding( substr( $bytes, 2 ), 'UTF-8', 'UTF-16BE' );
		}
		if ( ! mb_check_encoding( $bytes, 'UTF-8' ) ) {
			self::reject( 'encoding' );
		}
		$delimiter = self::delimiter( $bytes );
		$stream    = fopen( 'php://temp/maxmemory:2097152', 'w+b' );
		fwrite( $stream, $bytes );
		rewind( $stream );
		$rows   = array();
		$number = 0;
		while ( true ) {
			$cells = fgetcsv( $stream, 0, $delimiter, '"', '' );
			if ( false === $cells ) {
				break;
			}
			++$number;
			if ( array( null ) === $cells ) {
				continue;
			}
			$line = array();
			foreach ( $cells as $cell ) {
				$cell   = null === $cell ? '' : (string) $cell;
				$line[] = '' === $cell ? null : $cell;
			}
			if ( array() === array_filter( $line, static fn( $v ): bool => null !== $v ) ) {
				continue;
			}
			if ( count( $rows ) >= $max_rows + 1 ) {
				fclose( $stream );
				self::reject( 'rows' );
			}
			$rows[ $number ] = $line;
		}
		fclose( $stream );
		return new Sheet( false, static fn() => $rows );
	}

	private static function delimiter( string $bytes ): string {
		$end   = strcspn( $bytes, "\r\n" );
		$first = (string) preg_replace( '/"[^"]*"/', '', substr( $bytes, 0, $end ) );
		$best  = ',';
		$count = -1;
		foreach ( array( ',', ';', "\t" ) as $candidate ) {
			$n = substr_count( $first, $candidate );
			if ( $n > $count ) {
				$best  = $candidate;
				$count = $n;
			}
		}
		return $best;
	}

	private static function reject( string $reason ): never {
		DomainError::raise( ErrorCode::FILE_REJECTED, array( 'reason' => $reason ) );
	}
}
