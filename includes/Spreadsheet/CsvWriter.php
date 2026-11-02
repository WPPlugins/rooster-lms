<?php

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams to php://output, not the WordPress filesystem.

namespace RoosterLMS\Spreadsheet;

defined( 'ABSPATH' ) || exit;

final class CsvWriter {

	private $out;

	public function __construct( $out, array $headers ) {
		$this->out = $out;
		fwrite( $this->out, "\xEF\xBB\xBF" );
		$this->add_row( $headers );
	}

	public function add_row( array $cells ): void {
		$row = array();
		foreach ( array_values( $cells ) as $cell ) {
			$row[] = is_int( $cell ) || is_float( $cell ) ? (string) $cell : self::escape( (string) $cell );
		}
		fputcsv( $this->out, $row, ',', '"', '' );
	}

	public static function escape( string $v ): string {
		return '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $v : $v;
	}
}
