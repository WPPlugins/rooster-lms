<?php

namespace RoosterLMS\Assessment\Reports;

use RoosterLMS\Import\MasterStudy\QuizDecoder;

defined( 'ABSPATH' ) || exit;

final class RecordedAnswer {

	private const MAX_PIECES = 64;

	public static function undecoded( array $response ): bool {
		return ! empty( $response['imported'] ) && ! isset( $response['o'] ) && ! isset( $response['m'] ) && ! isset( $response['g'] ) && ! isset( $response['t'] ) && ! isset( $response['r'] );
	}

	public static function text( string $raw ): string {
		$raw = trim( str_replace( QuizDecoder::SEP, ',', QuizDecoder::unmark( $raw ) ) );
		if ( '' === $raw ) {
			return '';
		}
		$pieces = str_contains( $raw, '%' ) ? explode( ',', $raw ) : array( $raw );
		$out    = array();
		foreach ( array_slice( $pieces, 0, self::MAX_PIECES ) as $piece ) {
			$keys = QuizDecoder::keys( (string) $piece );
			$text = array() === $keys ? '' : (string) end( $keys );
			$text = trim( (string) preg_replace( '/^\(?[\p{L}\d]{1,2}[.)]\s+/u', '', $text ) );
			$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
			if ( '' !== $text ) {
				$out[] = $text;
			}
		}
		return implode( ' · ', $out );
	}
}
