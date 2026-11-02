<?php

namespace RoosterLMS\Media;

defined( 'ABSPATH' ) || exit;

final class PdfPages {

	public const MAX_BYTES = 67108864;

	private const MAX_STREAM = 16777216;

	public static function of_attachment( int $attachment_id ): ?int {
		$file = $attachment_id > 0 ? (string) get_attached_file( $attachment_id, true ) : '';
		return '' === $file ? null : self::of_file( $file );
	}

	public static function of_file( string $file ): ?int {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}
		$size = (int) filesize( $file );
		if ( $size <= 0 || $size > self::MAX_BYTES ) {
			return null;
		}
		$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		return false === $data ? null : self::of_bytes( $data );
	}

	public static function of_bytes( string $data ): ?int {
		if ( ! str_starts_with( ltrim( substr( $data, 0, 1024 ) ), '%PDF-' ) ) {
			return null;
		}
		$texts = array( $data );
		foreach ( self::object_streams( $data ) as $text ) {
			$texts[] = $text;
		}
		$count = 0;
		$leafs = 0;
		foreach ( $texts as $text ) {
			$count  = max( $count, self::tree_count( $text ) );
			$leafs += (int) preg_match_all( '#/Type\s*/Page(?![A-Za-z])#', $text );
		}
		$pages = $count > 0 ? $count : $leafs;
		return $pages > 0 ? min( $pages, MediaProgressService::MAX_PAGES ) : null;
	}

	private static function tree_count( string $text ): int {
		$best = 0;
		if ( ! preg_match_all( '#/Type\s*/Pages(?![A-Za-z])#', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return 0;
		}
		foreach ( $m[0] as $hit ) {
			$dict = self::enclosing_dict( $text, (int) $hit[1] );
			if ( '' !== $dict && preg_match( '#/Count\s+(\d+)#', $dict, $c ) ) {
				$best = max( $best, (int) $c[1] );
			}
		}
		return $best;
	}

	private static function enclosing_dict( string $text, int $offset ): string {
		$depth = 0;
		$start = -1;
		for ( $i = $offset; $i > 0 && $offset - $i < 65536; --$i ) {
			$pair = substr( $text, $i - 1, 2 );
			if ( '>>' === $pair ) {
				++$depth;
				--$i;
			} elseif ( '<<' === $pair ) {
				if ( 0 === $depth ) {
					$start = $i + 1;
					break;
				}
				--$depth;
				--$i;
			}
		}
		if ( $start < 0 ) {
			return '';
		}
		$depth = 0;
		$out   = '';
		$len   = strlen( $text );
		for ( $i = $start; $i < $len - 1 && $i - $start < 262144; ++$i ) {
			$pair = substr( $text, $i, 2 );
			if ( '<<' === $pair ) {
				++$depth;
				++$i;
				continue;
			}
			if ( '>>' === $pair ) {
				if ( 0 === $depth ) {
					return $out;
				}
				--$depth;
				++$i;
				continue;
			}
			if ( 0 === $depth ) {
				$out .= $text[ $i ];
			}
		}
		return '';
	}

	private static function object_streams( string $data ): array {
		$out = array();
		if ( ! preg_match_all( '#/Type\s*/ObjStm(?![A-Za-z])#', $data, $m, PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $m[0] as $hit ) {
			$at = (int) $hit[1];
			if ( ! preg_match( '#>>\s*stream\r?\n#', $data, $s, PREG_OFFSET_CAPTURE, $at ) || (int) $s[0][1] - $at > 4000 ) {
				continue;
			}
			$from   = (int) $s[0][1] + strlen( (string) $s[0][0] );
			$before = substr( $data, max( 0, $at - 4000 ), min( $at, 4000 ) );
			$open   = strrpos( $before, 'obj' );
			$dict   = ( false === $open ? '' : substr( $before, $open ) ) . substr( $data, $at, (int) $s[0][1] - $at );
			$end    = strpos( $data, 'endstream', $from );
			if ( ! str_contains( $dict, '/FlateDecode' ) || false === $end ) {
				continue;
			}
			$raw  = substr( $data, $from, $end - $from );
			$text = @gzuncompress( $raw, self::MAX_STREAM ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a corrupt stream is skipped.
			if ( false === $text ) {
				$text = @gzuncompress( rtrim( $raw, "\r\n" ), self::MAX_STREAM ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- idem.
			}
			if ( is_string( $text ) ) {
				$out[] = $text;
			}
			if ( count( $out ) >= 200 ) {
				break;
			}
		}
		return $out;
	}
}
